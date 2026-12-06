<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\Round;
use App\Models\User;
use App\Services\DailyProgress;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\BuildsGameSchema;
use Tests\TestCase;

/**
 * The play streak and daily missions are read from games actually finished,
 * and a mission pays once.
 */
class DailyProgressTest extends TestCase
{
    use BuildsGameSchema;

    private Game $game;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGameSchema();
        $this->game = Game::where('slug', 'number-merge-2048')->firstOrFail();

        // Wednesday 2 December 2026, midday in Addis Ababa.
        Carbon::setTestNow(Carbon::parse('2026-12-02 09:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_new_player_has_no_streak_and_untouched_missions(): void
    {
        $summary = app(DailyProgress::class)->summary($this->user('abebe'));

        $this->assertSame(0, $summary['streak']['current']);
        $this->assertFalse($summary['streak']['played_today']);
        $this->assertCount(7, $summary['streak']['week']);
        $this->assertTrue($summary['streak']['week'][2]['is_today']);
        $this->assertCount(3, $summary['missions']);
        $this->assertSame([0, 0, 0], array_column($summary['missions'], 'progress'));
    }

    public function test_the_streak_counts_back_from_today_and_stops_at_a_missed_day(): void
    {
        $user = $this->user('sara');
        foreach ([0, 1, 2, 4] as $daysAgo) { // three days running, then a gap
            $this->round($user, 100, now()->subDays($daysAgo));
        }

        $summary = app(DailyProgress::class)->summary($user);

        $this->assertSame(3, $summary['streak']['current']);
        $this->assertTrue($summary['streak']['played_today']);
        $this->assertSame([true, true, true, false, false, false, false], array_column($summary['streak']['week'], 'played'));
    }

    public function test_not_having_played_yet_today_keeps_yesterdays_streak_alive(): void
    {
        $user = $this->user('dawit');
        $this->round($user, 100, now()->subDay());
        $this->round($user, 100, now()->subDays(2));

        $summary = app(DailyProgress::class)->summary($user);

        $this->assertSame(2, $summary['streak']['current']);
        $this->assertFalse($summary['streak']['played_today']);
    }

    public function test_a_long_streak_is_counted_past_the_first_month(): void
    {
        $user = $this->user('hana');
        for ($daysAgo = 0; $daysAgo < 45; $daysAgo++) {
            $this->round($user, 100, now()->subDays($daysAgo));
        }

        $this->assertSame(45, app(DailyProgress::class)->summary($user)['streak']['current']);
    }

    public function test_the_day_turns_over_at_midnight_in_ethiopia_not_utc(): void
    {
        $user = $this->user('late');
        // 22:30 UTC on Tuesday is 01:30 on Wednesday in Addis Ababa: that is today.
        $this->round($user, 100, Carbon::parse('2026-12-01 22:30:00', 'UTC')->setTimezone(config('app.timezone')));

        $this->assertTrue(app(DailyProgress::class)->summary($user)['streak']['played_today']);
    }

    public function test_a_multiplayer_game_counts_as_playing_and_towards_its_mission(): void
    {
        $user = $this->user('versus');
        DB::table('multiplayer_participants')->insert([
            'room_id' => 1, 'user_id' => $user->id, 'status' => 'finished', 'completed_game' => true,
            'final_rank' => 1, 'joined_at' => now(), 'finished_at' => now(),
        ]);

        $summary = app(DailyProgress::class)->summary($user);
        $versus = collect($summary['missions'])->first(fn ($m) => in_array($m['key'], ['finish_challenge', 'win_challenge']));

        $this->assertSame(1, $summary['streak']['current']);
        $this->assertTrue($versus['done']);
    }

    public function test_beating_an_earlier_best_is_noticed_but_a_first_play_is_not(): void
    {
        config(['games.daily_missions' => [[['key' => 'beat_best', 'measure' => 'beat_best', 'target' => 1, 'reward' => 10]]]]);
        $user = $this->user('best');

        $this->round($user, 500, now());
        $this->assertFalse(app(DailyProgress::class)->summary($user)['missions'][0]['done']);

        $this->round($user, 300, now()->subDays(3));
        $this->assertTrue(app(DailyProgress::class)->summary($user)['missions'][0]['done']);
    }

    public function test_a_finished_mission_pays_once(): void
    {
        config(['games.daily_missions' => [[['key' => 'play_3', 'measure' => 'rounds', 'target' => 3, 'reward' => 5]]]]);
        $user = $this->user('claimer', 100);
        Sanctum::actingAs($user);

        $this->round($user, 10, now());
        $this->round($user, 10, now());
        $this->postJson('/api/v1/user/daily/missions/play_3/claim')->assertStatus(422);

        $this->round($user, 10, now());
        $this->postJson('/api/v1/user/daily/missions/play_3/claim')
            ->assertOk()
            ->assertJsonPath('data.user_tokens', 105)
            ->assertJsonPath('data.mission.claimed', true);

        $this->postJson('/api/v1/user/daily/missions/play_3/claim')->assertStatus(422);
        $this->assertSame(105, $user->fresh()->tokens_balance);

        $this->getJson('/api/v1/user/daily')
            ->assertOk()
            ->assertJsonPath('data.missions.0.claimed', true)
            ->assertJsonPath('data.bonus.available', true);
    }

    public function test_a_mission_that_is_not_todays_cannot_be_collected(): void
    {
        Sanctum::actingAs($this->user('guesser'));

        $this->postJson('/api/v1/user/daily/missions/not-a-mission/claim')->assertStatus(422);
    }

    private function round(User $user, int $score, Carbon $completedAt): Round
    {
        return Round::create([
            'user_id' => $user->id,
            'game_id' => $this->game->id,
            'seed' => 'seed',
            'score' => $score,
            'status' => 'completed',
            'started_at' => $completedAt,
            'completed_at' => $completedAt,
        ]);
    }
}
