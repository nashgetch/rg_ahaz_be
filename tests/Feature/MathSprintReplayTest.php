<?php

namespace Tests\Feature;

use App\Models\Leaderboard;
use App\Models\Round;
use App\Services\Games\Replay\MathSprintReplay;
use App\Services\Games\Replay\ReplayRejected;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/**
 * Math Sprint Duel is scored on the server: it deals the sums, replays the
 * answers and times the app logged against them and its own clock, and its
 * total is the one that counts, whatever the app claims.
 */
class MathSprintReplayTest extends TestCase
{
    use BuildsGameSchema;

    private const API = '/api/v1';

    private const SEED = 'a3f1c0de5b7e9d2466a1f0c3b8e7d6a5c4b3a2918f7e6d5c4b3a29180f1e2d3c';

    /** The game as it runs in production: a one-minute round. */
    private const LIVE = ['time_limit' => 60];

    private MathSprintReplay $game;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();
        $this->game = new MathSprintReplay();
    }

    public function test_the_deal_is_the_same_for_the_same_seed_and_small(): void
    {
        $deal = $this->game->deal(self::SEED, self::LIVE);

        $this->assertSame($deal, $this->game->deal(self::SEED, self::LIVE));
        $this->assertNotSame($deal, $this->game->deal(str_repeat('b', 64), self::LIVE));

        // No time limit in the config is a one-minute round too.
        $this->assertSame($deal, $this->game->deal(self::SEED, []));

        $this->assertCount(3, $deal['tiers']);
        $this->assertLessThan(3000, strlen(json_encode($deal)), 'a few KB at most');

        // More sums than a minute has room for, at any level.
        $this->assertGreaterThanOrEqual(35, count($deal['tiers'][0]));
        $this->assertGreaterThanOrEqual(15, count($deal['tiers'][2]));

        foreach ($deal['tiers'] as $tier => $sums) {
            foreach ($sums as $sum) {
                [$difficulty, $form, $a, $b] = $sum;
                $this->assertLessThanOrEqual($tier, $difficulty, 'no level deals sums above its own');
                $this->assertGreaterThanOrEqual(0, $this->game->answerTo($sum));
                if ($form === 3) {
                    $this->assertSame(0, $a % $b, 'a division always comes out whole');
                }
            }
        }

        // The first level is all easy; the later ones mix harder sums in.
        $this->assertSame([0], array_values(array_unique(array_column($deal['tiers'][0], 0))));
        $this->assertContains(2, array_column($deal['tiers'][2], 0));
    }

    public function test_an_honest_round_through_the_api_gets_its_true_score(): void
    {
        $alice = $this->user('alice');
        $start = $this->as($alice)->postJson(self::API . '/games/math-sprint-duel/start')->assertOk();
        $roundId = $start->json('data.round_id');
        $deal = $start->json('data.deal');
        $this->assertSame($deal, Round::find($roundId)->game_data['deal']);

        $easy = $deal['tiers'][0];
        $next = $deal['tiers'][1];
        $log = [];

        // Ten easy sums, each right within two seconds. Ten points each, half as
        // much again for speed, and the streak multiplier growing every third:
        // 3 x 15, 3 x floor(12 x 1.5), 3 x floor(14 x 1.5), floor(17 x 1.5).
        foreach (range(0, 9) as $i) {
            $log[] = [$this->game->answerTo($easy[$i]), 2000];
        }
        $expected = 45 + 54 + 63 + 25;

        // Ten solved: the next level's list. A wrong answer and a skip, which
        // each reset the streak, then a slow right answer: plain points.
        $log[] = [$this->game->answerTo($next[0]) + 1, 3000];
        $log[] = [-1, 1000];
        $log[] = [$this->game->answerTo($next[2]), 7000];
        $expected += [10, 20][$next[2][0]];

        $this->travel(55)->seconds();
        $this->as($alice)->postJson(self::API . '/games/math-sprint-duel/submit', [
            'round_id' => $roundId, 'score' => 11000, 'completion_time' => 55, 'moves' => $log,
        ])->assertOk()->assertJsonPath('data.score', $expected);

        $this->assertSame($expected, (int) Round::find($roundId)->score);
        $this->assertSame($expected, (int) Leaderboard::current()->where('user_id', $alice->id)->value('best_score'));
    }

    public function test_a_round_given_up_with_nothing_played_scores_nothing(): void
    {
        $bob = $this->user('bob');
        $roundId = $this->as($bob)->postJson(self::API . '/games/math-sprint-duel/start')->assertOk()->json('data.round_id');

        $this->travel(8)->seconds();
        $this->as($bob)->postJson(self::API . '/games/math-sprint-duel/submit', [
            'round_id' => $roundId, 'score' => 9000, 'completion_time' => 8, 'moves' => [],
        ])->assertOk()->assertJsonPath('data.score', 0);
    }

    public function test_a_forged_log_through_the_api_is_flagged_and_scores_nothing(): void
    {
        $mallory = $this->user('mallory');
        $roundId = $this->as($mallory)->postJson(self::API . '/games/math-sprint-duel/start')->assertOk()->json('data.round_id');

        // Four skips: the game has three.
        $this->travel(30)->seconds();
        $this->as($mallory)->postJson(self::API . '/games/math-sprint-duel/submit', [
            'round_id' => $roundId, 'score' => 5000, 'completion_time' => 30,
            'moves' => [[-1, 900], [-1, 900], [-1, 900], [-1, 900]],
        ])->assertStatus(422);

        $round = Round::find($roundId);
        $this->assertTrue((bool) $round->is_flagged);
        $this->assertSame(0, (int) $round->score);
        $this->assertStringStartsWith('Replay:', $round->flag_reason);
    }

    public function test_wrong_answers_earn_only_what_they_are_worth(): void
    {
        $deal = $this->game->deal(self::SEED, self::LIVE);
        $easy = $deal['tiers'][0];

        // Every answer wrong: nothing, however many there are.
        $wrong = array_map(fn ($sum) => [$this->game->answerTo($sum) + 1, 2000], array_slice($easy, 0, 10));
        $this->assertSame(0, $this->game->score($deal, $wrong, 60, self::LIVE));

        // The answers to other sums are not the answers to these: the sums come
        // in the server's order, not the one a log would like.
        $one = [[$this->game->answerTo($easy[0]), 7000]];
        $this->assertSame(10, $this->game->score($deal, $one, 60, self::LIVE));

        // Right, wrong, right: the wrong one breaks the streak and the next
        // right answer starts again at plain points.
        $log = [];
        foreach (range(0, 3) as $i) {
            $log[] = [$this->game->answerTo($easy[$i]), 7000];
        }
        $log[] = [$this->game->answerTo($easy[4]) + 3, 7000];
        $log[] = [$this->game->answerTo($easy[5]), 7000];
        $this->assertSame(10 + 10 + 10 + 12 + 0 + 10, $this->game->score($deal, $log, 60, self::LIVE));
    }

    public function test_the_speed_bonus_is_for_answers_within_five_whole_seconds(): void
    {
        $deal = $this->game->deal(self::SEED, self::LIVE);
        $answer = $this->game->answerTo($deal['tiers'][0][0]);

        $this->assertSame(15, $this->game->score($deal, [[$answer, 5999]], 60, self::LIVE));
        $this->assertSame(10, $this->game->score($deal, [[$answer, 6000]], 60, self::LIVE));
    }

    public function test_logs_that_could_not_come_from_the_game_are_rejected(): void
    {
        $deal = $this->game->deal(self::SEED, self::LIVE);
        $answer = $this->game->answerTo($deal['tiers'][0][0]);

        $impossible = [
            'answer as text' => [[(string) $answer, 2000]],
            'time as text' => [[$answer, '2000']],
            'fractional time' => [[$answer, 2000.5]],
            'negative time' => [[$answer, -5]],
            'absurd time' => [[$answer, 99999999]],
            'answer below a skip' => [[-2, 2000]],
            'answer longer than the pad types' => [[10000000, 2000]],
            'extra fields' => [[$answer, 2000, 1]],
            'keyed entry' => [['a' => $answer, 'ms' => 2000]],
            'not an entry' => [42],
            'keyed log' => ['first' => [$answer, 2000]],
            'more answers than sums dealt' => array_fill(0, count($deal['tiers'][0]) + 1, [1, 2000]),
            'four skips' => [[-1, 500], [-1, 500], [$answer, 2000], [-1, 500], [-1, 500]],
        ];

        foreach ($impossible as $what => $log) {
            try {
                $this->game->score($deal, $log, 60, self::LIVE);
                $this->fail("Accepted a log with {$what}");
            } catch (ReplayRejected) {
                $this->addToAssertionCount(1);
            }
        }

        // A round with nothing dealt cannot be replayed at all.
        $this->expectException(ReplayRejected::class);
        $this->game->score([], [[$answer, 2000]], 60, self::LIVE);
    }

    public function test_impossible_speed_is_cut_down_to_what_the_clock_allows(): void
    {
        $deal = $this->game->deal(self::SEED, self::LIVE);

        // A script that answers thirty sums in no time at all, twenty seconds
        // after the round started. Each answer is counted at the fastest a
        // person could give it, plus the pause the game shows between sums, so
        // only the first dozen or so fit; the rest are left out.
        $instant = $this->perfectLog($deal, 30, 0);
        $capped = $this->game->score($deal, $instant, 20, self::LIVE);

        $this->assertGreaterThan(0, $capped);
        $this->assertLessThanOrEqual($this->game->score($deal, $this->perfectLog($deal, 13, 1000), 60, self::LIVE), $capped);
        $this->assertLessThan($this->game->score($deal, $this->perfectLog($deal, 30, 400), 60, self::LIVE), $capped);

        // In a round the server has only just opened, the slack has room for
        // one answer; twenty-nine more change nothing.
        $this->assertSame(0, $this->game->score($deal, $this->perfectLog($deal, 30, 2000), 0, self::LIVE)
            - $this->game->score($deal, $this->perfectLog($deal, 1, 2000), 0, self::LIVE));

        // Even the best possible script stays far inside the plausibility limit.
        $best = $this->game->score($deal, $this->perfectLog($deal, count($deal['tiers'][0]), 0), 60, self::LIVE);
        $this->assertLessThan(config('games.integrity.math-sprint-duel.max_score'), $best);
    }

    public function test_times_must_fit_inside_the_round_however_long_the_player_waits(): void
    {
        $deal = $this->game->deal(self::SEED, self::LIVE);
        $easy = $deal['tiers'][0];

        // Three slow answers of 25 seconds each, with the pauses between them:
        // the third lands after the minute is up, so only two count, however
        // late the log is sent in.
        $log = [];
        foreach (range(0, 2) as $i) {
            $log[] = [$this->game->answerTo($easy[$i]), 25000];
        }
        $this->assertSame(20, $this->game->score($deal, $log, 60, self::LIVE));
        $this->assertSame(20, $this->game->score($deal, $log, 5000, self::LIVE));

        // And by the server's clock: after 30 seconds only the first has happened.
        $this->assertSame(10, $this->game->score($deal, $log, 30, self::LIVE));

        // A slow network makes the server's time longer, never the score lower.
        $honest = $this->perfectLog($deal, 12, 2500);
        $this->assertSame(
            $this->game->score($deal, $honest, 50, self::LIVE),
            $this->game->score($deal, $honest, 90, self::LIVE)
        );
    }

    /**
     * A log of right answers only, each taking the same time, following the
     * levels the way the game does: ten solved moves on to the next list.
     */
    private function perfectLog(array $deal, int $answers, int $ms): array
    {
        $used = [0, 0, 0];
        $log = [];
        for ($solved = 0; $solved < $answers; $solved++) {
            $tier = min(2, intdiv($solved, 10));
            $log[] = [$this->game->answerTo($deal['tiers'][$tier][$used[$tier]++]), $ms];
        }

        return $log;
    }
}
