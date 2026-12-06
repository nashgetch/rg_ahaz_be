<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\GamePeriodStats;
use App\Models\Leaderboard;
use App\Models\Round;
use App\Models\User;
use App\Models\YearlyLeaderboard;
use App\Services\HistoricalLeaderboardService;
use Illuminate\Support\Carbon;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/**
 * Guards the leaderboards: totals stay correct, ranks are real, and a client
 * cannot simply post the score it wants.
 */
class LeaderboardIntegrityTest extends TestCase
{
    use BuildsGameSchema;

    private Game $game;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();
        $this->game = Game::where('slug', 'number-merge-2048')->firstOrFail();
    }

    // ------------------------------------------------------------- writing

    public function test_scores_accumulate_on_live_monthly_and_yearly_boards(): void
    {
        $alice = $this->user('alice');
        $service = app(HistoricalLeaderboardService::class);

        foreach ([100, 400, 250] as $score) {
            $service->updateLeaderboards($alice, $this->game, $score);
        }

        $expected = ['best_score' => 400, 'total_score' => 750, 'total_plays' => 3, 'average_score' => '250.00'];

        $live = Leaderboard::current()->where('user_id', $alice->id)->get();
        $monthly = Leaderboard::monthly(now()->format('Ym'))->where('user_id', $alice->id)->get();
        $yearly = YearlyLeaderboard::where('user_id', $alice->id)->where('year', now()->year)->get();

        foreach ([$live, $monthly, $yearly] as $rows) {
            $this->assertCount(1, $rows, 'exactly one row per board');
            $this->assertSame($expected, $rows->first()->only(array_keys($expected)));
        }

        $this->assertSame(1, GamePeriodStats::where('period_type', 'monthly')->count());
    }

    public function test_rebuild_files_rounds_under_the_period_they_were_played_and_does_not_double_count(): void
    {
        $alice = $this->user('alice');
        $this->round($alice, 300, Carbon::parse('2025-03-10 12:00:00'));
        $this->round($alice, 500, Carbon::parse('2025-03-11 12:00:00'));
        $this->round($alice, 200, Carbon::parse('2026-01-05 12:00:00'));
        $this->round($alice, 99999, Carbon::parse('2026-01-06 12:00:00'), flagged: true);

        $this->artisan('leaderboards:rebuild', ['--force' => true])->assertSuccessful();
        $this->artisan('leaderboards:rebuild', ['--force' => true])->assertSuccessful();

        $live = Leaderboard::current()->where('user_id', $alice->id)->sole();
        $this->assertSame([500, 1000, 3], [$live->best_score, $live->total_score, $live->total_plays]);

        $march = Leaderboard::monthly('202503')->where('user_id', $alice->id)->sole();
        $this->assertSame([500, 800, 2], [$march->best_score, $march->total_score, $march->total_plays]);

        $this->assertSame(1, Leaderboard::monthly('202601')->where('user_id', $alice->id)->count());
        $this->assertSame(2, YearlyLeaderboard::where('user_id', $alice->id)->count());
        $this->assertSame(2, GamePeriodStats::where('period_type', 'monthly')->where('total_plays', '>', 0)->count());
    }

    // ------------------------------------------------------------- reading

    public function test_player_rank_counts_the_players_above_and_the_whole_board(): void
    {
        [$alice, $bob, $carol] = [$this->user('alice'), $this->user('bob'), $this->user('carol')];
        $service = app(HistoricalLeaderboardService::class);
        $service->updateLeaderboards($alice, $this->game, 900);
        $service->updateLeaderboards($bob, $this->game, 500);
        $service->updateLeaderboards($carol, $this->game, 100);

        $this->as($bob)->getJson("/api/v1/leaderboards/games/{$this->game->slug}/rank")
            ->assertOk()
            ->assertJsonPath('data.rank', 2)
            ->assertJsonPath('data.total_players', 3)
            ->assertJsonPath('data.user_entry.best_score', 500);

        $this->as($this->user('dave'))->getJson("/api/v1/leaderboards/games/{$this->game->slug}/rank")
            ->assertOk()
            ->assertJsonPath('data.rank', null)
            ->assertJsonPath('data.total_players', 3);
    }

    public function test_game_board_is_ordered_and_reports_every_player(): void
    {
        $service = app(HistoricalLeaderboardService::class);
        foreach ([['alice', 900], ['bob', 500], ['carol', 100]] as [$name, $score]) {
            $service->updateLeaderboards($this->user($name), $this->game, $score);
        }

        $response = $this->getJson("/api/v1/leaderboards/games/{$this->game->slug}?limit=2")->assertOk();

        $this->assertSame(['alice', 'bob'], array_column(array_column($response->json('data.leaderboard'), 'user'), 'name'));
        $this->assertSame(3, $response->json('data.total_players'));
    }

    public function test_a_new_score_shows_up_on_the_players_own_stats_immediately(): void
    {
        $alice = $this->user('alice');
        $service = app(HistoricalLeaderboardService::class);

        $service->updateLeaderboards($alice, $this->game, 100);
        $this->as($alice)->getJson('/api/v1/leaderboards/player/stats')->assertJsonPath('data.overall.highest_score', 100);

        $service->updateLeaderboards($alice, $this->game, 700);
        $this->as($alice)->getJson('/api/v1/leaderboards/player/stats')->assertJsonPath('data.overall.highest_score', 700);
    }

    public function test_public_share_page_loads(): void
    {
        $alice = $this->user('alice');
        app(HistoricalLeaderboardService::class)->updateLeaderboards($alice, $this->game, 640);

        $this->getJson("/api/v1/stats/share/{$alice->id}")
            ->assertOk()
            ->assertJsonPath('data.user.name', 'alice')
            ->assertJsonPath('data.stats.overall.highest_score', 640);

        $this->getJson('/api/v1/stats/share/999999')->assertNotFound();
    }

    public function test_all_games_board_and_top_players_load(): void
    {
        app(HistoricalLeaderboardService::class)->updateLeaderboards($this->user('alice'), $this->game, 640);

        $this->getJson('/api/v1/leaderboards')->assertOk()->assertJsonPath('data.leaderboards.0.total_score', 640);
        $this->getJson('/api/v1/leaderboards/top-players')->assertOk()->assertJsonPath('data.players.0.user.name', 'alice');
    }

    public function test_cache_clear_endpoint_is_gone(): void
    {
        $this->as($this->user('alice'))->postJson('/api/v1/leaderboards/clear-cache')->assertNotFound();
    }

    // ------------------------------------------------------- score integrity

    public function test_an_arbitrary_score_is_rejected_and_never_reaches_the_board(): void
    {
        $alice = $this->user('alice');
        $roundId = $this->startRound($alice);
        $this->travel(30)->seconds();

        $this->as($alice)->postJson("/api/v1/games/{$this->game->slug}/submit", [
            'round_id' => $roundId, 'score' => 999999999, 'completion_time' => 30,
        ])->assertStatus(422);

        $round = Round::findOrFail($roundId);
        $this->assertTrue($round->is_flagged);
        $this->assertSame(0, $round->score);
        $this->assertSame(0, Leaderboard::count());
        $this->assertSame(0, $alice->fresh()->earned_tokens_balance);
    }

    public function test_a_score_too_fast_for_the_elapsed_time_is_rejected(): void
    {
        $alice = $this->user('alice');
        $roundId = $this->startRound($alice);
        $this->travel(10)->seconds();

        // Within the absolute cap, but impossible in ten seconds of play.
        $this->as($alice)->postJson("/api/v1/games/{$this->game->slug}/submit", [
            'round_id' => $roundId, 'score' => 50000, 'completion_time' => 300,
        ])->assertStatus(422);

        $this->assertSame(0, Leaderboard::count());
    }

    public function test_waiting_past_the_time_limit_does_not_bypass_the_check(): void
    {
        $alice = $this->user('alice');
        $roundId = $this->startRound($alice);
        $this->travel(2)->hours();

        $this->as($alice)->postJson("/api/v1/games/{$this->game->slug}/submit", [
            'round_id' => $roundId, 'score' => 999999999, 'completion_time' => 300,
        ])->assertStatus(422);

        $this->assertSame(0, Leaderboard::count());
    }

    public function test_a_plausible_score_is_accepted_and_ranked(): void
    {
        $alice = $this->user('alice');
        $roundId = $this->startRound($alice);
        $this->travel(200)->seconds();

        $this->as($alice)->postJson("/api/v1/games/{$this->game->slug}/submit", [
            'round_id' => $roundId, 'score' => 12000, 'completion_time' => 200,
        ])->assertOk()->assertJsonPath('data.score', 12000);

        $this->assertSame(12000, Leaderboard::current()->where('user_id', $alice->id)->value('best_score'));

        // Submitting the same round again changes nothing.
        $this->as($alice)->postJson("/api/v1/games/{$this->game->slug}/submit", [
            'round_id' => $roundId, 'score' => 20000, 'completion_time' => 200,
        ])->assertOk()->assertJsonPath('data.already_completed', true);

        $this->assertSame(1, Leaderboard::current()->where('user_id', $alice->id)->value('total_plays'));
    }

    public function test_reward_scales_with_score_instead_of_always_paying_the_maximum(): void
    {
        $this->game->update(['max_score_reward' => 150]);

        $this->assertSame(150, $this->game->calculateReward(20000));
        $this->assertSame(150, $this->game->calculateReward(90000));
        $this->assertSame(75, $this->game->calculateReward(10000));
        $this->assertSame(8, $this->game->calculateReward(1000));
        $this->assertSame(1, $this->game->calculateReward(4));
        $this->assertSame(0, $this->game->calculateReward(0));
    }

    public function test_round_seed_stays_on_the_server_while_the_round_is_live(): void
    {
        $alice = $this->user('alice');
        $codebreaker = Game::where('slug', 'codebreaker')->firstOrFail();

        $first = $this->as($alice)->postJson("/api/v1/games/{$codebreaker->slug}/start")->assertOk();
        $resumed = $this->as($alice)->postJson("/api/v1/games/{$codebreaker->slug}/start")->assertOk();

        $round = Round::findOrFail($first->json('data.round_id'));

        $this->assertSame(64, strlen($round->seed));
        $this->assertNotSame($round->seed, $first->json('data.seed'));
        $this->assertNotSame($round->seed, $resumed->json('data.seed'));
        $this->assertStringNotContainsString($round->seed, $first->getContent());
        $this->assertStringNotContainsString($round->game_data['secret_code'], json_encode($first->json('data.game_data')));
    }

    // -------------------------------------------------------------- helpers

    private function startRound(User $user): int
    {
        $roundId = $this->as($user)->postJson("/api/v1/games/{$this->game->slug}/start")->assertOk()->json('data.round_id');

        // These tests guard the plausibility limits that back up replay scoring.
        // A round with no deal (one started before replay existed) is judged by
        // those limits alone, so take the deal away.
        Round::findOrFail($roundId)->update(['game_data' => []]);

        return $roundId;
    }

    private function round(User $user, int $score, Carbon $completedAt, bool $flagged = false): Round
    {
        return Round::create([
            'user_id' => $user->id,
            'game_id' => $this->game->id,
            'seed' => 'seed',
            'score' => $score,
            'status' => 'completed',
            'is_flagged' => $flagged,
            'started_at' => $completedAt,
            'completed_at' => $completedAt,
        ]);
    }
}
