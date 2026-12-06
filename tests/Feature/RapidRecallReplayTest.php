<?php

namespace Tests\Feature;

use App\Models\Round;
use App\Services\Games\Replay\RapidRecallReplay;
use App\Services\Games\Replay\ReplayRejected;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/**
 * Rapid Recall is scored on the server: it deals the sequences, replays what
 * the player tapped on each try, and its total is the one that counts.
 */
class RapidRecallReplayTest extends TestCase
{
    use BuildsGameSchema;

    private const API = '/api/v1';
    private const SEED = 'a3f1c2d4e5b60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();
    }

    public function test_the_deal_is_the_same_for_the_same_seed_and_fits_every_try(): void
    {
        $game = new RapidRecallReplay();
        $deal = $game->deal(self::SEED, []);

        $this->assertSame($deal, $game->deal(self::SEED, []));
        $this->assertNotSame($deal, $game->deal(str_repeat('b', 64), []));

        // 13 levels and the two wrong tries a player survives; 15 items and 4 decoys at most.
        $this->assertCount(15, $deal['seqs']);
        foreach ($deal['seqs'] as $seq) {
            $this->assertCount(19, $seq);
            $this->assertCount(19, array_unique($seq), 'no item twice in one try');
            $this->assertGreaterThanOrEqual(0, min($seq));
            $this->assertLessThanOrEqual(24, max($seq));
        }
        $this->assertLessThan(2048, strlen(json_encode($deal)));
    }

    public function test_an_honest_round_gets_the_score_the_game_shows(): void
    {
        $alice = $this->user('alice');
        $start = $this->as($alice)->postJson(self::API . '/games/rapid-recall/start')->assertOk();
        $roundId = $start->json('data.round_id');
        $seqs = $start->json('data.deal.seqs');
        $this->assertSame(Round::findOrFail($roundId)->game_data['deal']['seqs'], $seqs);

        // Level 1 right, level 2 right, level 3 wrong, level 3 right.
        $log = [
            array_slice($seqs[0], 0, 3),                 // 100 + 50 + 0 + 60  = 210
            array_slice($seqs[1], 0, 4),                 // 100 + 100 + 25 + 80 = 305
            array_reverse(array_slice($seqs[2], 0, 5)),  // a life and the streak gone
            array_slice($seqs[3], 0, 5),                 // 100 + 150 + 0 + 100 = 350
        ];

        $this->travel(60)->seconds();
        $this->as($alice)->postJson(self::API . '/games/rapid-recall/submit', [
            'round_id' => $roundId, 'score' => 999999, 'completion_time' => 60, 'moves' => $log,
        ])->assertOk()->assertJsonPath('data.score', 865);

        $this->assertSame(865, Round::findOrFail($roundId)->score);
    }

    public function test_a_perfect_round_scores_10140_and_stays_inside_the_plausibility_limits(): void
    {
        $game = new RapidRecallReplay();
        $deal = $game->deal(self::SEED, []);

        $log = [];
        foreach (range(1, 13) as $level) {
            $log[] = array_slice($deal['seqs'][$level - 1], 0, $level + 2);
        }

        // Sum over levels 1..13 of 100 + 50L + 25(L-1) + 20(L+2).
        $this->assertSame(10140, $game->score($deal, $log, 280, []));

        // It cannot be played in less than the count, the showing and the verdicts take.
        $this->expectException(ReplayRejected::class);
        $game->score($deal, $log, 200, []);
    }

    public function test_three_wrong_tries_end_the_round_and_nothing_counts_after(): void
    {
        $game = new RapidRecallReplay();
        $deal = $game->deal(self::SEED, []);
        $right = fn (int $try, int $length) => array_slice($deal['seqs'][$try], 0, $length);
        $wrong = fn (int $try, int $length) => array_reverse($right($try, $length));

        // Right, then three wrong tries at level 2: only the first scores.
        $log = [$right(0, 3), $wrong(1, 4), $wrong(2, 4), $wrong(3, 4)];
        $this->assertSame(210, $game->score($deal, $log, 120, []));

        // A decoy in place of an item is simply a wrong try.
        $withDecoy = $right(0, 3);
        $withDecoy[2] = $deal['seqs'][0][3];
        $this->assertSame(0, $game->score($deal, [$withDecoy], 120, []));

        // Nothing can follow the last life.
        $this->expectException(ReplayRejected::class);
        $game->score($deal, [...$log, $right(4, 4)], 120, []);
    }

    /** @dataProvider forgedLogs */
    public function test_a_log_that_could_not_be_played_is_rejected(callable $forge): void
    {
        $game = new RapidRecallReplay();
        $deal = $game->deal(self::SEED, []);

        $this->expectException(ReplayRejected::class);
        $game->score($deal, $forge($deal['seqs']), 600, []);
    }

    public static function forgedLogs(): array
    {
        $right = fn (array $seqs, int $try, int $length) => array_slice($seqs[$try], 0, $length);

        return [
            'too few picks' => [fn ($seqs) => [array_slice($seqs[0], 0, 2)]],
            'too many picks' => [fn ($seqs) => [array_slice($seqs[0], 0, 4)]],
            'the sequence of a later level' => [fn ($seqs) => [array_slice($seqs[0], 0, 15)]],
            'an item that was not offered' => [fn ($seqs) => [[$seqs[0][0], $seqs[0][1], $seqs[0][10]]]],
            'an item that does not exist' => [fn ($seqs) => [[$seqs[0][0], $seqs[0][1], 99]]],
            'the same item twice' => [fn ($seqs) => [[$seqs[0][0], $seqs[0][0], $seqs[0][2]]]],
            'text for a number' => [fn ($seqs) => [array_map('strval', $right($seqs, 0, 3))]],
            'a try that is not a list' => [fn ($seqs) => ['score' => 99999]],
            'keys on the picks' => [fn ($seqs) => [['a' => $seqs[0][0], 'b' => $seqs[0][1], 'c' => $seqs[0][2]]]],
            'more tries than a round has' => [fn ($seqs) => array_fill(0, 16, $right($seqs, 0, 3))],
            'a try after the last level' => [function ($seqs) use ($right) {
                $log = [];
                foreach (range(1, 13) as $level) {
                    $log[] = $right($seqs, $level - 1, $level + 2);
                }
                $log[] = $right($seqs, 13, 15);

                return $log;
            }],
        ];
    }

    public function test_a_forged_log_through_the_api_is_flagged_and_scores_nothing(): void
    {
        $mallory = $this->user('mallory');
        $start = $this->as($mallory)->postJson(self::API . '/games/rapid-recall/start')->assertOk();
        $roundId = $start->json('data.round_id');

        $this->travel(60)->seconds();
        $this->as($mallory)->postJson(self::API . '/games/rapid-recall/submit', [
            'round_id' => $roundId, 'score' => 10140, 'completion_time' => 60, 'moves' => [[0, 0, 0]],
        ])->assertStatus(422);

        $round = Round::findOrFail($roundId);
        $this->assertSame(0, $round->score);
        $this->assertTrue((bool) $round->is_flagged);
    }

    public function test_a_claimed_score_with_no_log_earns_nothing(): void
    {
        $mallory = $this->user('mallory');
        $roundId = $this->as($mallory)->postJson(self::API . '/games/rapid-recall/start')->assertOk()->json('data.round_id');

        $this->travel(120)->seconds();
        $this->as($mallory)->postJson(self::API . '/games/rapid-recall/submit', [
            'round_id' => $roundId, 'score' => 10140, 'completion_time' => 120,
        ])->assertOk()->assertJsonPath('data.score', 0);
    }

    public function test_more_levels_than_the_clock_allows_are_rejected(): void
    {
        $mallory = $this->user('mallory');
        $start = $this->as($mallory)->postJson(self::API . '/games/rapid-recall/start')->assertOk();
        $roundId = $start->json('data.round_id');
        $seqs = $start->json('data.deal.seqs');

        // All 13 levels right: at least 250 seconds of counting, showing and tapping.
        $log = [];
        foreach (range(1, 13) as $level) {
            $log[] = array_slice($seqs[$level - 1], 0, $level + 2);
        }

        $this->travel(30)->seconds();
        $this->as($mallory)->postJson(self::API . '/games/rapid-recall/submit', [
            'round_id' => $roundId, 'score' => 10140, 'completion_time' => 30, 'moves' => $log,
        ])->assertStatus(422);

        $round = Round::findOrFail($roundId);
        $this->assertSame(0, $round->score);
        $this->assertTrue((bool) $round->is_flagged);
        $this->assertStringContainsString('Replay', $round->flag_reason);
    }

    public function test_the_clock_bound_is_exact_about_what_fits(): void
    {
        $game = new RapidRecallReplay();
        $deal = $game->deal(self::SEED, []);

        // One try at level 1: 3s count + 3 x 1.5s shown + 3 taps = 7.8s, less 3s of slack.
        $one = [array_slice($deal['seqs'][0], 0, 3)];
        $this->assertSame(210, $game->score($deal, $one, 5, []));

        // Two tries need 7.8 + 2 (verdict) + 3 + 4 x 1.6 = 19.2s: 17 on the clock is enough, 16 is not.
        $two = [...$one, array_slice($deal['seqs'][1], 0, 4)];
        $this->assertSame(515, $game->score($deal, $two, 17, []));

        try {
            $game->score($deal, $one, 4, []);
            $this->fail('One level in 4 seconds should be rejected');
        } catch (ReplayRejected) {
        }

        $this->expectException(ReplayRejected::class);
        $game->score($deal, $two, 16, []);
    }
}
