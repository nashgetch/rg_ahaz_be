<?php

namespace Tests\Feature;

use App\Models\Leaderboard;
use App\Models\Round;
use App\Services\Games\Replay\NumberMergeReplay;
use App\Services\Games\Replay\ReplayRejected;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/**
 * Number Merge 2048 is scored on the server: it deals the seed the tiles come
 * from, plays the app's log of swipes again on its own board, and its total is
 * the one that counts, whatever the app claims.
 */
class NumberMergeReplayTest extends TestCase
{
    use BuildsGameSchema;

    private const API = '/api/v1';
    private const CONFIG = ['time_limit' => 300];

    /**
     * A game played through the app's own rules (rg_ahaz_fe/utils/numberMerge.ts)
     * on seed 12345: 137 actions with undos and shuffles among them. The score
     * and the board are what the app showed at the end.
     */
    private const APP_LOG = 'RRUZDURUDRRRLULRRDULDLURDRLSULDULULURDURLURRDRUDLRURDRURRURDZLZSLRDLUZLLDULUZDURRRLULUZURLRLDURDUURZRUZDLLSZRULRSRULULURSRURUDUZRRLZRLSLZ';
    private const APP_SCORE = 1008;
    private const APP_MOVES = 108;
    private const APP_BOARD = [4, 16, 2, 4, 32, 4, 8, 2, 2, 2, 2, 128, 4, 4, 16, 8];

    private NumberMergeReplay $game;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();
        $this->game = new NumberMergeReplay();
    }

    public function test_the_deal_is_the_same_for_the_same_seed(): void
    {
        $seed = str_repeat('ab', 32);
        $deal = $this->game->deal($seed, self::CONFIG);

        $this->assertSame($deal, $this->game->deal($seed, self::CONFIG));
        $this->assertSame(['seed', 'size', 'start'], array_keys($deal));
        $this->assertIsInt($deal['seed']);
        $this->assertSame(4, $deal['size']);
        $this->assertSame(2, $deal['start']);
        $this->assertNotSame($deal['seed'], $this->game->deal(str_repeat('cd', 32), self::CONFIG)['seed']);
    }

    public function test_the_replay_arrives_where_the_app_did(): void
    {
        $deal = ['seed' => 12345, 'size' => 4, 'start' => 2];

        // The two starting tiles, before anything is played.
        $this->assertSame([2, 0, 0, 0, 0, 0, 0, 0, 0, 2, 0, 0, 0, 0, 0, 0], $this->game->play($deal, [], 60, self::CONFIG)['board']);

        $end = $this->game->play($deal, str_split(self::APP_LOG, 250), 60, self::CONFIG);
        $this->assertSame(self::APP_SCORE, $end['score']);
        $this->assertSame(self::APP_MOVES, $end['moves']);
        $this->assertSame(self::APP_BOARD, $end['board']);

        // However the letters are cut into strings, it is the same game.
        $this->assertSame(self::APP_SCORE, $this->game->score($deal, str_split(self::APP_LOG, 7), 60, self::CONFIG));
    }

    public function test_a_merge_scores_the_value_of_the_tile_it_makes(): void
    {
        // A start with two 2s in one row: a swipe along the row makes a 4, worth 4.
        $deal = $this->dealWhere(fn (array $board) => max(array_map(
            fn (array $row) => count(array_keys($row, 2, true)),
            array_chunk($board, 4)
        )) === 2);

        foreach (['L', 'R'] as $swipe) {
            $end = $this->game->play($deal, [$swipe], 60, self::CONFIG);
            $this->assertSame(4, $end['score']);
            $this->assertSame(1, $end['moves']);
            // The 4 and the one new tile are all that is on the board.
            $this->assertContains(array_sum($end['board']), [6, 8]);
        }

        // Merging never changes what the tiles add up to: each move adds only its new 2 or 4.
        $deal = ['seed' => 12345, 'size' => 4, 'start' => 2];
        $before = $this->game->play($deal, [], 60, self::CONFIG);
        for ($played = 1; $played <= 40; $played++) {
            $after = $this->game->play($deal, [substr(str_repeat('LDRU', 10), 0, $played)], 60, self::CONFIG);
            $moved = $after['moves'] - $before['moves'];
            $this->assertContains(array_sum($after['board']) - array_sum($before['board']), $moved ? [2, 4] : [0]);
            $this->assertGreaterThanOrEqual($before['score'], $after['score']);
            $before = $after;
        }
        $this->assertGreaterThan(0, $before['score']);
    }

    public function test_a_swipe_that_changes_nothing_is_passed_over(): void
    {
        // Both starting tiles already against the left edge: a swipe left moves nothing.
        $deal = $this->dealWhere(fn (array $board) => array_sum(array_column(array_chunk($board, 4), 0)) === array_sum($board));

        $start = $this->game->play($deal, [], 60, self::CONFIG);
        $this->assertSame($start, $this->game->play($deal, ['LLL'], 60, self::CONFIG), 'no move, no new tile');

        // And it leaves no trace: the game goes on as if it had not been there.
        $this->assertSame(
            $this->game->play($deal, ['RDUL'], 60, self::CONFIG),
            $this->game->play($deal, ['LLRDUL'], 60, self::CONFIG)
        );
    }

    public function test_undo_goes_back_and_the_same_tile_comes_again(): void
    {
        $deal = ['seed' => 777, 'size' => 4, 'start' => 2];

        $before = $this->game->play($deal, ['L'], 60, self::CONFIG);
        $after = $this->game->play($deal, ['LD'], 60, self::CONFIG);
        $undone = $this->game->play($deal, ['LDZ'], 60, self::CONFIG);
        $replayed = $this->game->play($deal, ['LDZD'], 60, self::CONFIG);

        $this->assertSame($before, $undone);
        $this->assertSame($after, $replayed, 'undoing cannot be used to fish for another tile');

        // Undo is one step: a second one in a row has nothing to take back.
        $this->expectException(ReplayRejected::class);
        $this->game->score($deal, ['LDZZ'], 60, self::CONFIG);
    }

    public function test_undo_before_any_move_is_rejected(): void
    {
        $this->expectException(ReplayRejected::class);
        $this->game->score(['seed' => 1, 'size' => 4, 'start' => 2], ['Z'], 60, self::CONFIG);
    }

    public function test_shuffle_is_locked_until_ten_moves(): void
    {
        $this->expectException(ReplayRejected::class);
        $this->game->score(['seed' => 12345, 'size' => 4, 'start' => 2], ['LDS'], 60, self::CONFIG);
    }

    public function test_a_log_that_is_not_moves_is_rejected(): void
    {
        $deal = ['seed' => 12345, 'size' => 4, 'start' => 2];
        $bad = [
            'a number' => [5],
            'an unknown letter' => ['LDX'],
            'lower case' => ['ld'],
            'an empty string' => [''],
            'a nested list' => [['L', 'D']],
            'keys' => ['a' => 'LD'],
            'an over-long string' => [str_repeat('L', 251)],
            'too many strings' => array_fill(0, 201, 'L'),
        ];

        foreach ($bad as $what => $log) {
            try {
                $this->game->score($deal, $log, 60, self::CONFIG);
                $this->fail("{$what} was accepted");
            } catch (ReplayRejected) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_only_as_many_moves_count_as_the_clock_allows(): void
    {
        $deal = ['seed' => 12345, 'size' => 4, 'start' => 2];
        $log = str_split(self::APP_LOG, 250);

        // 137 actions fit easily in a minute...
        $this->assertSame(self::APP_SCORE, $this->game->score($deal, $log, 60, self::CONFIG));

        // ...but not in no time at all: with 5 seconds of grace at 20 a second,
        // only the first 100 are played, and the rest earns nothing.
        $clamped = $this->game->play($deal, $log, 0, self::CONFIG);
        $this->assertSame($this->game->play($deal, [substr(self::APP_LOG, 0, 100)], 60, self::CONFIG), $clamped);
        $this->assertLessThan(self::APP_SCORE, $clamped['score']);

        // Waiting past the end of the round buys no more moves than the round holds.
        $long = [];
        for ($i = 0; $i < 200; $i++) {
            $long[] = str_repeat('LDRU', 62);
        }
        $this->assertSame(
            $this->game->score($deal, $long, 300, self::CONFIG),
            $this->game->score($deal, $long, 100000, self::CONFIG)
        );
    }

    public function test_an_honest_round_through_the_api_gets_the_true_score(): void
    {
        $alice = $this->user('alice');
        $start = $this->as($alice)->postJson(self::API . '/games/number-merge-2048/start')->assertOk();
        $roundId = $start->json('data.round_id');
        $deal = $start->json('data.deal');

        $this->assertSame(Round::find($roundId)->game_data['deal'], $deal);
        $this->assertSame(4, $deal['size']);

        // Play: swipe round and round. Whatever the seed, this merges something.
        $log = [str_repeat('LDRU', 50)];
        $true = $this->game->score($deal, $log, 60, self::CONFIG);
        $this->assertGreaterThan(0, $true);

        $this->travel(60)->seconds();
        $this->as($alice)->postJson(self::API . '/games/number-merge-2048/submit', [
            'round_id' => $roundId, 'score' => 59000, 'completion_time' => 60, 'moves' => $log,
        ])->assertOk()->assertJsonPath('data.score', $true);

        $this->assertSame($true, Round::find($roundId)->score);
        $this->assertSame($true, Leaderboard::current()->where('user_id', $alice->id)->value('best_score'));
    }

    public function test_a_claimed_score_with_no_moves_is_worth_nothing(): void
    {
        $mallory = $this->user('mallory');
        $roundId = $this->as($mallory)->postJson(self::API . '/games/number-merge-2048/start')->assertOk()->json('data.round_id');

        $this->travel(60)->seconds();
        $this->as($mallory)->postJson(self::API . '/games/number-merge-2048/submit', [
            'round_id' => $roundId, 'score' => 12000, 'completion_time' => 60,
        ])->assertOk()->assertJsonPath('data.score', 0);

        $this->assertSame(0, Round::find($roundId)->score);
    }

    public function test_an_impossible_log_through_the_api_flags_the_round(): void
    {
        $mallory = $this->user('mallory');
        $roundId = $this->as($mallory)->postJson(self::API . '/games/number-merge-2048/start')->assertOk()->json('data.round_id');

        $this->travel(60)->seconds();
        $this->as($mallory)->postJson(self::API . '/games/number-merge-2048/submit', [
            'round_id' => $roundId, 'score' => 12000, 'completion_time' => 60, 'moves' => ['LDRU', 'ZZ'],
        ])->assertStatus(422);

        $round = Round::find($roundId);
        $this->assertSame(0, $round->score);
        $this->assertTrue((bool) $round->is_flagged);
        $this->assertStringStartsWith('Replay:', $round->flag_reason);
    }

    /** The first deal whose starting board passes the test. */
    private function dealWhere(callable $test): array
    {
        for ($seed = 1; $seed < 5000; $seed++) {
            $deal = ['seed' => $seed, 'size' => 4, 'start' => 2];
            if ($test($this->game->play($deal, [], 60, self::CONFIG)['board'])) {
                return $deal;
            }
        }

        $this->fail('No such starting board');
    }
}
