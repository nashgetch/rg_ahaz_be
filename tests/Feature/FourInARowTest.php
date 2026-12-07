<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\MultiplayerRoom;
use App\Multiplayer\Games\FourInARow;
use Carbon\Carbon;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/** Four in a Row: discs fall, four in any line wins, a full board draws, turns are kept. */
class FourInARowTest extends TestCase
{
    use BuildsGameSchema;

    private const ALICE = 1;
    private const BOB = 2;
    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();
        $this->now = Carbon::parse('2026-12-08 12:00:00');
    }

    private function fresh(): array
    {
        return (new FourInARow())->start([['user_id' => self::ALICE, 'username' => 'alice'], ['user_id' => self::BOB, 'username' => 'bob']], $this->now);
    }

    /** Play columns alternately, Alice first. */
    private function play(array $state, array $columns): array
    {
        $game = new FourInARow();
        foreach ($columns as $i => $column) {
            $state = $game->act($state, $i % 2 === 0 ? self::ALICE : self::BOB, 'move', ['column' => $column], $this->now);
        }

        return $state;
    }

    public function test_discs_fall_to_the_lowest_free_space(): void
    {
        $state = $this->play($this->fresh(), [3, 3]);
        $this->assertSame(0, $state['board'][5][3]);
        $this->assertSame(1, $state['board'][4][3]);
        $this->assertSame(['column' => 3, 'row' => 4, 'seat' => 1], array_intersect_key($state['last_move'], array_flip(['column', 'row', 'seat'])));
    }

    public function test_four_across_down_and_diagonal_win(): void
    {
        $across = $this->play($this->fresh(), [0, 0, 1, 1, 2, 2, 3]);
        $this->assertSame('finished', $across['phase']);
        $this->assertSame(0, $across['winner']);
        $this->assertCount(4, $across['line']);

        $down = $this->play($this->fresh(), [6, 0, 6, 1, 6, 2, 6]);
        $this->assertSame(0, $down['winner']);

        // Alice builds a rising diagonal from (5,0) to (2,3).
        $diagonal = $this->play($this->fresh(), [0, 1, 1, 2, 2, 3, 2, 3, 3, 6, 3]);
        $this->assertSame(0, $diagonal['winner']);
        $this->assertEqualsCanonicalizing([[5, 0], [4, 1], [3, 2], [2, 3]], $diagonal['line']);

        $result = (new FourInARow())->result($diagonal);
        $this->assertSame(self::ALICE, $result['winner']);
    }

    public function test_full_columns_and_out_of_turn_moves_are_refused_and_a_full_board_draws(): void
    {
        $game = new FourInARow();
        $state = $this->play($this->fresh(), [0, 0, 0, 0, 0, 0]);
        $this->assertNotContains(['column' => 0], $game->view($state, self::ALICE)['legal_moves']);

        $this->expectException(\App\Multiplayer\GameRuleException::class);
        $game->act($state, self::BOB, 'move', ['column' => 1], $this->now);
    }

    public function test_a_board_filled_without_a_line_is_a_draw(): void
    {
        // Column pairs in the order 0,1 / 2,3 / 4,5 then 6, shifted every two rows: no four line up.
        $columns = [];
        foreach ([[0, 1], [2, 3], [4, 5], [1, 0], [3, 2], [5, 4]] as [$a, $b]) {
            for ($i = 0; $i < 3; $i++) {
                $columns[] = $a;
                $columns[] = $b;
            }
        }
        $state = $this->play($this->fresh(), array_merge($columns, [6, 6, 6, 6, 6, 6]));

        $this->assertSame('finished', $state['phase']);
        $this->assertTrue($state['draw']);
        $this->assertNull((new FourInARow())->result($state)['winner']);
    }

    public function test_a_room_plays_through_the_api_and_pays_the_winner(): void
    {
        $game = Game::where('slug', 'four-in-a-row')->firstOrFail();
        [$alice, $bob] = [$this->user('alice'), $this->user('bob')];
        $room = MultiplayerRoom::create([
            'host_user_id' => $alice->id, 'game_id' => $game->id, 'room_name' => 'Four',
            'max_players' => 2, 'current_players' => 0, 'status' => 'waiting',
        ]);
        $room->addParticipant($alice, true);
        $room->addParticipant($bob);
        foreach ([$alice, $bob] as $user) {
            $this->as($user)->postJson("/api/v1/multiplayer/rooms/{$room->room_code}/ready")->assertOk();
        }
        $this->as($alice)->postJson("/api/v1/multiplayer/rooms/{$room->room_code}/start")->assertOk();

        $base = "/api/v1/multiplayer/play/rooms/{$room->room_code}";
        $state = $this->as($alice)->postJson("{$base}/start")->assertOk()->json('data.state');
        $first = $state['players'][$state['turn']]['user_id'] === $alice->id ? $alice : $bob;
        $second = $first->is($alice) ? $bob : $alice;

        foreach ([0, 1, 0, 1, 0, 1] as $i => $column) {
            $this->as($i % 2 === 0 ? $first : $second)->postJson("{$base}/action", ['type' => 'move', 'data' => ['column' => $column]])->assertOk();
        }
        $this->as($second)->postJson("{$base}/action", ['type' => 'move', 'data' => ['column' => 5]])->assertStatus(422);
        $final = $this->as($first)->postJson("{$base}/action", ['type' => 'move', 'data' => ['column' => 0]])->assertOk();

        $final->assertJsonPath('data.room_status', 'completed')->assertJsonPath('data.result.winner_user_id', $first->id);
        $this->assertSame(15, $first->fresh()->earned_tokens_balance);
    }
}
