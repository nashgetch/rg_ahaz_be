<?php

namespace Tests\Feature;

use App\Multiplayer\GameRuleException;
use App\Multiplayer\Games\Ludo;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

/** Ludo with the dice under the test's control. */
class ScriptedLudo extends Ludo
{
    /** @var int[] */
    public array $dice = [];

    protected function rollDie(): int
    {
        return $this->dice === [] ? parent::rollDie() : array_shift($this->dice);
    }
}

class LudoTest extends TestCase
{
    private const ALICE = 1;
    private const BOB = 2;

    private Carbon $now;
    private ScriptedLudo $game;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::parse('2026-12-04 12:00:00');
        $this->game = new ScriptedLudo();
    }

    private function start(int $players = 2): array
    {
        $all = [['user_id' => 1, 'username' => 'alice'], ['user_id' => 2, 'username' => 'bob'], ['user_id' => 3, 'username' => 'carol'], ['user_id' => 4, 'username' => 'dave']];

        return $this->game->start(array_slice($all, 0, $players), $this->now);
    }

    private function roll(array $state, int $userId, int $die): array
    {
        $this->game->dice = [$die];

        return $this->game->act($state, $userId, 'roll', [], $this->now);
    }

    private function move(array $state, int $userId, int $token): array
    {
        return $this->game->act($state, $userId, 'move', ['token' => $token], $this->now);
    }

    public function test_a_six_is_needed_to_leave_base_and_earns_another_roll(): void
    {
        $state = $this->start();
        $this->assertSame([0, 2], array_column($state['players'], 'colour'), 'two players sit opposite each other');

        // No six: nothing can move, the turn passes.
        $state = $this->roll($state, self::ALICE, 4);
        $this->assertSame(1, $state['turn']);
        $this->assertSame('no_move', $state['last_roll']['outcome']);

        $state = $this->roll($state, self::BOB, 6);
        $this->assertSame('move', $state['stage']);
        $this->assertSame([0, 1, 2, 3], $this->game->view($state, self::BOB)['legal_moves']);

        $state = $this->move($state, self::BOB, 0);
        $this->assertSame([0, -1, -1, -1], $state['players'][1]['tokens']);
        $this->assertSame(1, $state['turn'], 'a six earns another roll');
        $this->assertSame('roll', $state['stage']);
    }

    public function test_moves_must_be_made_in_turn_and_in_order(): void
    {
        $state = $this->start();

        $this->refused(fn () => $this->game->act($state, self::BOB, 'roll', [], $this->now));
        $this->refused(fn () => $this->move($state, self::ALICE, 0));

        $state = $this->roll($state, self::ALICE, 6);
        $this->refused(fn () => $this->game->act($state, self::ALICE, 'roll', [], $this->now));
        $this->refused(fn () => $this->move($state, self::ALICE, 7));
    }

    public function test_landing_on_an_opponent_sends_it_home_and_earns_another_roll(): void
    {
        $state = $this->start();
        // Alice (start square 0) stands on shared square 30; Bob (start square 26) is 3 behind it.
        $state['players'][0]['tokens'][0] = 30;
        $state['players'][1]['tokens'][0] = 1;   // square 27
        $state['turn'] = 1;

        $state = $this->roll($state, self::BOB, 3);
        $state = $this->move($state, self::BOB, 0);

        $this->assertSame(-1, $state['players'][0]['tokens'][0], 'captured token is back in base');
        $this->assertSame([['seat' => 0, 'token' => 0]], $state['last_move']['captured']);
        $this->assertSame(1, $state['turn'], 'a capture earns another roll');
    }

    public function test_tokens_on_safe_squares_cannot_be_captured(): void
    {
        $state = $this->start();
        // Shared square 34 is a star. Alice is on it; Bob lands on it too.
        $state['players'][0]['tokens'][0] = 34;
        $state['players'][1]['tokens'][0] = 6;   // square 32
        $state['turn'] = 1;

        $state = $this->move($this->roll($state, self::BOB, 2), self::BOB, 0);

        $this->assertSame(34, $state['players'][0]['tokens'][0]);
        $this->assertSame([], $state['last_move']['captured']);
        $this->assertSame(0, $state['turn']);
    }

    public function test_home_needs_an_exact_roll_and_tokens_in_the_home_column_are_untouchable(): void
    {
        $state = $this->start();
        $state['players'][0]['tokens'] = [54, 56, 56, 56];

        // Two away from home: a 5 does not fit, so there is no move.
        $state = $this->roll($state, self::ALICE, 5);
        $this->assertSame(1, $state['turn']);

        $state = $this->roll($state, self::BOB, 3);   // Bob has nothing out
        $state = $this->roll($state, self::ALICE, 2);
        $this->assertSame([0], $this->game->view($state, self::ALICE)['legal_moves']);

        $state = $this->move($state, self::ALICE, 0);
        $this->assertSame('finished', $state['phase']);
        $this->assertSame(self::ALICE, $this->game->result($state)['winner']);
        $this->assertSame(['user_id' => self::ALICE, 'score' => 4], $this->game->result($state)['ranking'][0]);
    }

    public function test_three_sixes_in_a_row_lose_the_turn(): void
    {
        $state = $this->start();

        $state = $this->move($this->roll($state, self::ALICE, 6), self::ALICE, 0);
        $state = $this->move($this->roll($state, self::ALICE, 6), self::ALICE, 0);
        $this->assertSame(6, $state['players'][0]['tokens'][0]);

        $state = $this->roll($state, self::ALICE, 6);
        $this->assertSame('three_sixes', $state['last_roll']['outcome']);
        $this->assertSame(1, $state['turn']);
        $this->assertSame(6, $state['players'][0]['tokens'][0], 'the third six moves nothing');
    }

    public function test_an_absent_player_is_played_for_and_then_removed(): void
    {
        $state = $this->start(3);
        $clock = $this->now->copy();

        // Alice never acts; the others roll low numbers and pass.
        for ($i = 0; $i < 30 && !$state['players'][0]['out']; $i++) {
            if ($state['turn'] === 0) {
                $clock = $clock->copy()->addSeconds(21);
                $this->game->dice = [3];
                $state = $this->game->tick($state, $clock);
            } else {
                $this->game->dice = [2];
                $state = $this->game->act($state, $state['players'][$state['turn']]['user_id'], 'roll', [], $clock);
            }
        }

        $this->assertTrue($state['players'][0]['out']);
        $this->assertSame('playing', $state['phase'], 'two players remain');
        $this->assertNotSame(0, $state['turn']);

        // When only one is left, that player wins.
        $state = $this->game->forfeit($state, self::BOB, $clock);
        $this->assertSame('finished', $state['phase']);
        $this->assertSame(3, $this->game->result($state)['winner']);
    }

    public function test_random_games_always_finish_with_a_winner(): void
    {
        $game = new Ludo();

        foreach ([2, 3, 4] as $players) {
            for ($round = 0; $round < 10; $round++) {
                $state = $this->game->start(array_map(fn ($i) => ['user_id' => $i, 'username' => "p{$i}"], range(1, $players)), $this->now);

                for ($step = 0; $step < 20000 && $state['phase'] === 'playing'; $step++) {
                    $userId = $state['players'][$state['turn']]['user_id'];
                    $view = $game->view($state, $userId);

                    $state = $view['can_roll']
                        ? $game->act($state, $userId, 'roll', [], $this->now)
                        : $game->act($state, $userId, 'move', ['token' => $view['legal_moves'][array_rand($view['legal_moves'])]], $this->now);

                    foreach ($state['players'] as $player) {
                        foreach ($player['tokens'] as $progress) {
                            $this->assertTrue($progress >= -1 && $progress <= Ludo::HOME);
                        }
                    }
                }

                $this->assertSame('finished', $state['phase'], "{$players}-player game {$round} did not finish");
                $result = $game->result($state);
                $this->assertNotNull($result['winner']);
                $this->assertCount($players, $result['ranking']);
                $this->assertSame(4, $result['ranking'][0]['score']);
            }
        }
    }

    private function refused(callable $action): void
    {
        try {
            $action();
            $this->fail('The action should have been refused.');
        } catch (GameRuleException $e) {
            $this->addToAssertionCount(1);
        }
    }
}
