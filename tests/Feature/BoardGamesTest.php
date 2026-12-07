<?php

namespace Tests\Feature;

use App\Multiplayer\GameRuleException;
use App\Multiplayer\Games\Dama;
use App\Multiplayer\Games\Gebeta;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

/**
 * The rules of the turn-based board games, tested directly on their state
 * (no database or HTTP needed: a game is a pure state machine).
 */
class BoardGamesTest extends TestCase
{
    private const ALICE = 1;
    private const BOB = 2;

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::parse('2026-12-03 12:00:00');
    }

    private function players(): array
    {
        return [['user_id' => self::ALICE, 'username' => 'alice'], ['user_id' => self::BOB, 'username' => 'bob']];
    }

    // -------------------------------------------------------------- Gebeta

    public function test_gebeta_sowing_extra_turn_and_passing_the_turn(): void
    {
        $game = new Gebeta();
        $state = $game->start($this->players(), $this->now);

        $this->assertSame([4, 4, 4, 4, 4, 4, 0, 4, 4, 4, 4, 4, 4, 0], $state['board']);
        $this->assertSame(0, $state['turn']);

        // Four seeds from the third pit: the last lands in Alice's store, so she moves again.
        $state = $game->act($state, self::ALICE, 'move', ['pit' => 2], $this->now);
        $this->assertSame([4, 4, 0, 5, 5, 5, 1, 4, 4, 4, 4, 4, 4, 0], $state['board']);
        $this->assertSame(0, $state['turn']);
        $this->assertTrue($state['last_move']['extra_turn']);

        // Five seeds from the last pit: one in the store, four on Bob's side. Turn passes.
        $state = $game->act($state, self::ALICE, 'move', ['pit' => 5], $this->now);
        $this->assertSame([4, 4, 0, 5, 5, 0, 2, 5, 5, 5, 5, 4, 4, 0], $state['board']);
        $this->assertSame(1, $state['turn']);
        $this->assertSame(48, array_sum($state['board']), 'no seed is ever lost');
    }

    public function test_gebeta_refuses_moves_out_of_turn_and_from_empty_pits(): void
    {
        $game = new Gebeta();
        $state = $game->start($this->players(), $this->now);

        $this->expectRefusal(fn () => $game->act($state, self::BOB, 'move', ['pit' => 0], $this->now));

        $state = $game->act($state, self::ALICE, 'move', ['pit' => 2], $this->now);
        $this->expectRefusal(fn () => $game->act($state, self::ALICE, 'move', ['pit' => 2], $this->now));
        $this->expectRefusal(fn () => $game->act($state, self::ALICE, 'move', ['pit' => 9], $this->now));
    }

    public function test_gebeta_capture_takes_the_opposite_pit(): void
    {
        $game = new Gebeta();
        $state = $game->start($this->players(), $this->now);
        //                 Alice's pits        store  Bob's pits          store
        $state['board'] = [1, 0, 3, 0, 0, 2,   5,     0, 0, 0, 6, 7, 0,    4];

        // One seed from the first pit lands in Alice's empty second pit, opposite Bob's 7.
        $state = $game->act($state, self::ALICE, 'move', ['pit' => 0], $this->now);

        $this->assertSame(8, $state['last_move']['captured']);
        $this->assertSame([0, 0, 3, 0, 0, 2, 13, 0, 0, 0, 6, 0, 0, 4], $state['board']);
        $this->assertSame(1, $state['turn']);
    }

    public function test_gebeta_ends_when_a_side_is_empty_and_the_most_seeds_win(): void
    {
        $game = new Gebeta();
        $state = $game->start($this->players(), $this->now);
        $state['board'] = [0, 0, 0, 0, 0, 1, 20, 3, 0, 0, 0, 0, 2, 22];

        $state = $game->act($state, self::ALICE, 'move', ['pit' => 5], $this->now);

        $this->assertSame('finished', $state['phase']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 21, 0, 0, 0, 0, 0, 0, 27], $state['board']);
        $result = $game->result($state);
        $this->assertSame(self::BOB, $result['winner']);
        $this->assertSame([['user_id' => self::BOB, 'score' => 27], ['user_id' => self::ALICE, 'score' => 21]], $result['ranking']);
    }

    // ---------------------------------------------------------------- Dama

    public function test_dama_starts_with_twelve_men_each_and_seven_opening_moves(): void
    {
        $game = new Dama();
        $state = $game->start($this->players(), $this->now);

        $this->assertSame([12, 12], $game->view($state, self::ALICE)['scores']);
        $this->assertCount(7, $game->view($state, self::ALICE)['legal_moves']);
        $this->assertSame([], $game->view($state, self::BOB)['legal_moves'], 'not Bob\'s turn');

        $state = $game->act($state, self::ALICE, 'move', ['from' => [5, 0], 'to' => [4, 1]], $this->now);
        $this->assertSame('a', $state['board'][4][1]);
        $this->assertSame(1, $state['turn']);

        // Men do not move backwards or onto light squares.
        $this->expectRefusal(fn () => $game->act($state, self::BOB, 'move', ['from' => [2, 1], 'to' => [1, 0]], $this->now));
        $this->expectRefusal(fn () => $game->act($state, self::BOB, 'move', ['from' => [2, 1], 'to' => [3, 1]], $this->now));
    }

    public function test_dama_capture_is_compulsory_and_a_double_jump_must_continue(): void
    {
        $game = new Dama();
        $state = $this->damaPosition($game, [
            [5, 2, 'a'], [5, 6, 'a'],
            [4, 3, 'b'], [2, 5, 'b'], [0, 1, 'b'],
        ]);

        $moves = $game->view($state, self::ALICE)['legal_moves'];
        $this->assertCount(1, $moves, 'only the capture is offered');
        $this->expectRefusal(fn () => $game->act($state, self::ALICE, 'move', ['from' => [5, 6], 'to' => [4, 5]], $this->now));

        $state = $game->act($state, self::ALICE, 'move', ['from' => [5, 2], 'to' => [3, 4]], $this->now);
        $this->assertSame('', $state['board'][4][3]);
        $this->assertSame(0, $state['turn'], 'the same piece must capture again');
        $this->assertSame([3, 4], $state['must_continue']);

        // Only the piece that just captured may move now.
        $this->expectRefusal(fn () => $game->act($state, self::ALICE, 'move', ['from' => [5, 6], 'to' => [4, 5]], $this->now));

        $state = $game->act($state, self::ALICE, 'move', ['from' => [3, 4], 'to' => [1, 6]], $this->now);
        $this->assertSame('', $state['board'][2][5]);
        $this->assertNull($state['must_continue']);
        $this->assertSame(1, $state['turn']);

        // The other player can see the whole turn: both jumps and both pieces taken.
        $this->assertSame([[5, 2], [3, 4], [1, 6]], $state['last_move']['path']);
        $this->assertSame([[4, 3], [2, 5]], $state['last_move']['taken']);
        $this->assertSame(0, $state['last_move']['seat']);
        $this->assertSame([2, 1], $game->view($state, self::ALICE)['scores']);
    }

    public function test_dama_men_capture_backwards_and_are_crowned_on_the_far_row(): void
    {
        $game = new Dama();
        $state = $this->damaPosition($game, [[3, 2, 'a'], [4, 3, 'b'], [1, 2, 'a'], [0, 7, 'b']]);

        $state = $game->act($state, self::ALICE, 'move', ['from' => [3, 2], 'to' => [5, 4]], $this->now);
        $this->assertSame('a', $state['board'][5][4], 'a backward capture, still a man');

        $state = $game->act($state, self::BOB, 'move', ['from' => [0, 7], 'to' => [1, 6]], $this->now);
        $state = $game->act($state, self::ALICE, 'move', ['from' => [1, 2], 'to' => [0, 1]], $this->now);
        $this->assertSame('A', $state['board'][0][1]);
        $this->assertTrue($state['last_move']['promoted']);
    }

    public function test_dama_kings_fly_and_capture_from_a_distance(): void
    {
        $game = new Dama();
        $state = $this->damaPosition($game, [[7, 0, 'A'], [4, 3, 'b'], [0, 1, 'b']]);

        $landings = array_map(fn ($move) => $move['to'], $game->view($state, self::ALICE)['legal_moves']);
        $this->assertEqualsCanonicalizing([[3, 4], [2, 5], [1, 6], [0, 7]], $landings, 'any empty square beyond the captured piece');

        $state = $game->act($state, self::ALICE, 'move', ['from' => [7, 0], 'to' => [1, 6]], $this->now);
        $this->assertSame('', $state['board'][4][3]);
        $this->assertSame('A', $state['board'][1][6]);
    }

    public function test_dama_is_won_by_taking_the_last_piece(): void
    {
        $game = new Dama();
        $state = $this->damaPosition($game, [[5, 2, 'a'], [4, 3, 'b']]);

        $state = $game->act($state, self::ALICE, 'move', ['from' => [5, 2], 'to' => [3, 4]], $this->now);

        $this->assertSame('finished', $state['phase']);
        $this->assertSame(self::ALICE, $game->result($state)['winner']);
    }

    // ------------------------------------------------------- Dama: Egregna

    public function test_egregna_pawns_only_go_forwards_and_must_capture(): void
    {
        $game = new Dama();

        // A pawn behind Alice's pawn is safe: pawns never capture backwards.
        $state = $this->damaPosition($game, [[3, 2, 'a'], [4, 3, 'b'], [6, 5, 'a'], [0, 7, 'b']], variant: 'egregna');
        $moves = $game->view($state, self::ALICE)['legal_moves'];
        $this->assertEmpty(array_filter($moves, fn ($move) => $move['captures']), 'no backward capture');
        $this->assertNotEmpty($moves);

        // A pawn in front must be taken, and no other pawn may move instead.
        $state = $this->damaPosition($game, [[5, 2, 'a'], [4, 3, 'b'], [6, 5, 'a'], [0, 7, 'b']], variant: 'egregna');
        $moves = $game->view($state, self::ALICE)['legal_moves'];
        $this->assertSame([['from' => [5, 2], 'to' => [3, 4], 'captures' => [4, 3]]], $moves);
        $this->expectRefusal(fn () => $game->act($state, self::ALICE, 'move', ['from' => [6, 5], 'to' => [5, 4]], $this->now));

        $state = $game->act($state, self::ALICE, 'move', ['from' => [5, 2], 'to' => [3, 4]], $this->now);
        $this->assertSame('', $state['board'][4][3]);
    }

    public function test_egregna_pawns_cannot_capture_a_king(): void
    {
        $game = new Dama();
        $state = $this->damaPosition($game, [[5, 2, 'a'], [4, 3, 'B'], [0, 7, 'b']], variant: 'egregna');

        $moves = $game->view($state, self::ALICE)['legal_moves'];

        $this->assertSame([['from' => [5, 2], 'to' => [4, 1], 'captures' => null]], $moves, 'only the plain step is offered');
    }

    public function test_egregna_kings_step_one_square_and_capturing_a_pawn_is_optional(): void
    {
        $game = new Dama();
        $state = $this->damaPosition($game, [[4, 3, 'A'], [3, 4, 'b'], [0, 7, 'b']], variant: 'egregna');

        $moves = $game->view($state, self::ALICE)['legal_moves'];
        $landings = array_map(fn ($move) => $move['to'], $moves);

        // One square each way, plus the single jump over the pawn. No flying.
        $this->assertEqualsCanonicalizing([[3, 2], [5, 2], [5, 4], [2, 5]], $landings);
        $this->assertSame([3, 4], collect($moves)->firstWhere('to', [2, 5])['captures']);

        // The king may simply walk away instead of capturing.
        $walked = $game->act($state, self::ALICE, 'move', ['from' => [4, 3], 'to' => [5, 2]], $this->now);
        $this->assertSame('b', $walked['board'][3][4]);

        // Or take the pawn, landing right behind it.
        $took = $game->act($state, self::ALICE, 'move', ['from' => [4, 3], 'to' => [2, 5]], $this->now);
        $this->assertSame('', $took['board'][3][4]);
        $this->assertSame('A', $took['board'][2][5]);
    }

    public function test_egregna_a_king_must_capture_a_king(): void
    {
        $game = new Dama();
        $state = $this->damaPosition($game, [[4, 3, 'A'], [3, 4, 'B'], [6, 1, 'a'], [0, 7, 'b']], variant: 'egregna');

        $moves = $game->view($state, self::ALICE)['legal_moves'];

        $this->assertSame([['from' => [4, 3], 'to' => [2, 5], 'captures' => [3, 4]]], $moves);
        $this->expectRefusal(fn () => $game->act($state, self::ALICE, 'move', ['from' => [6, 1], 'to' => [5, 0]], $this->now));
    }

    public function test_egregna_pawn_keeps_capturing_and_is_crowned_at_the_far_row(): void
    {
        $game = new Dama();
        $state = $this->damaPosition($game, [[4, 1, 'a'], [3, 2, 'b'], [1, 4, 'b'], [7, 0, 'b']], variant: 'egregna');

        $state = $game->act($state, self::ALICE, 'move', ['from' => [4, 1], 'to' => [2, 3]], $this->now);
        $this->assertSame(0, $state['turn'], 'a second pawn can be taken with the same piece');

        $state = $game->act($state, self::ALICE, 'move', ['from' => [2, 3], 'to' => [0, 5]], $this->now);
        $this->assertSame('A', $state['board'][0][5]);
        $this->assertSame(1, $state['turn']);
    }

    public function test_the_variant_comes_from_the_room_and_defaults_to_tankegna(): void
    {
        $game = new Dama();

        $this->assertSame('tankegna', $game->start($this->players(), $this->now)['variant']);
        $this->assertSame('egregna', $game->start($this->players(), $this->now, ['variant' => 'egregna'])['variant']);
        $this->assertSame('tankegna', $game->start($this->players(), $this->now, ['variant' => 'made-up'])['variant']);
    }

    // ------------------------------------------------------ shared engine

    public function test_an_absent_players_turn_is_played_for_them_and_three_misses_forfeit(): void
    {
        $game = new Gebeta();
        $state = $game->start($this->players(), $this->now);

        // Nothing happens before the deadline.
        $this->assertSame($state, $game->tick($state, $this->now->copy()->addSeconds(29)));

        $state = $game->tick($state, $this->now->copy()->addSeconds(31));
        $this->assertSame(1, $state['move_count']);
        $this->assertTrue($state['last_move']['timed_out']);
        $this->assertSame(1, $state['players'][0]['missed_turns']);
        $this->assertSame(48, array_sum($state['board']));

        // Bob plays normally each time; Alice never comes back.
        $clock = $this->now->copy()->addSeconds(31);
        for ($i = 0; $i < 12 && $state['phase'] === 'playing'; $i++) {
            if ($state['turn'] === 1) {
                $move = $game->view($state, self::BOB)['legal_moves'][0];
                $state = $game->act($state, self::BOB, 'move', $move, $clock);
            } else {
                $clock = $clock->copy()->addSeconds(31);
                $state = $game->tick($state, $clock);
            }
        }

        $this->assertSame('finished', $state['phase']);
        $this->assertTrue($state['players'][0]['out']);
        $this->assertSame(self::BOB, $game->result($state)['winner']);
    }

    public function test_leaving_gives_the_game_to_the_other_player(): void
    {
        $game = new Dama();
        $state = $game->forfeit($game->start($this->players(), $this->now), self::BOB, $this->now);

        $this->assertSame('finished', $state['phase']);
        $this->assertSame(self::ALICE, $game->result($state)['winner']);
        $this->expectRefusal(fn () => $game->act($state, self::ALICE, 'move', ['from' => [5, 0], 'to' => [4, 1]], $this->now));
    }

    public function test_random_games_always_finish_and_never_break_the_rules(): void
    {
        foreach ([[new Gebeta(), []], [new Dama(), ['variant' => 'tankegna']], [new Dama(), ['variant' => 'egregna']]] as [$game, $options]) {
            for ($round = 0; $round < 25; $round++) {
                mt_srand($round + 1);
                $state = $game->start($this->players(), $this->now, $options);
                $total = $game instanceof Gebeta ? 48 : null;

                for ($move = 0; $move < 2000 && $state['phase'] === 'playing'; $move++) {
                    $userId = $state['players'][$state['turn']]['user_id'];
                    $moves = $game->view($state, $userId)['legal_moves'];
                    $this->assertNotEmpty($moves, 'a player to move always has a move');
                    $state = $game->act($state, $userId, 'move', $moves[mt_rand(0, count($moves) - 1)], $this->now);

                    if ($total) {
                        $this->assertSame($total, array_sum($state['board']));
                    }
                }

                $this->assertSame('finished', $state['phase'], $game::slug() . " game {$round} did not finish");
                $this->assertNotNull($game->result($state));
            }
        }
    }

    // -------------------------------------------------------------- helpers

    private function damaPosition(Dama $game, array $pieces, int $turn = 0, string $variant = 'tankegna'): array
    {
        $state = $game->start($this->players(), $this->now, ['variant' => $variant]);
        $state['board'] = array_fill(0, 8, array_fill(0, 8, ''));
        foreach ($pieces as [$row, $col, $piece]) {
            $state['board'][$row][$col] = $piece;
        }
        $state['turn'] = $turn;

        return $state;
    }

    private function expectRefusal(callable $move): void
    {
        try {
            $move();
            $this->fail('The move should have been refused.');
        } catch (GameRuleException $e) {
            $this->addToAssertionCount(1);
        }
    }
}
