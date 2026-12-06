<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A player's day: the run of days they have played, and today's missions.
 *
 * Nothing here is stored as it happens. Both are read from what the player
 * actually finished (solo rounds and multiplayer games), so every way a game
 * can end counts, and past play counts from the first day this ships. Only
 * collected mission rewards are written down, so each is paid once.
 */
class DailyProgress
{
    /** Days fetched per query while walking a streak backwards. */
    private const WINDOW_DAYS = 30;

    /** A streak is not counted past this many days. */
    private const MAX_STREAK_DAYS = 3650;

    public function summary(User $user): array
    {
        $today = $this->today();
        $played = $this->playedDays($user, $today->subDays(self::WINDOW_DAYS - 1), $today);

        $missions = $this->missions($user, $today);

        return [
            'date' => $today->toDateString(),
            'streak' => [
                'current' => $this->streak($user, $today, $played),
                'played_today' => isset($played[$today->toDateString()]),
                'week' => $this->week($today, $played),
            ],
            'bonus' => [
                'available' => $user->canClaimDailyBonus(),
                'tokens' => (int) config('games.daily_bonus_tokens', 10),
            ],
            'missions' => $missions,
            'recent' => $this->recent($user),
        ];
    }

    /** The player's last few finished solo games. */
    private function recent(User $user): array
    {
        return DB::table('rounds')
            ->join('games', 'games.id', '=', 'rounds.game_id')
            ->where('rounds.user_id', $user->id)
            ->where('rounds.status', 'completed')
            ->orderByDesc('rounds.completed_at')
            ->limit(3)
            ->get(['rounds.id', 'games.title as game', 'games.slug', 'rounds.score', 'rounds.reward_tokens', 'rounds.completed_at'])
            ->map(fn ($round) => [
                'id' => $round->id,
                'game' => $round->game,
                'slug' => $round->slug,
                'score' => (int) $round->score,
                'tokens' => (int) $round->reward_tokens,
                'completed_at' => CarbonImmutable::parse($round->completed_at, config('app.timezone'))->toIso8601String(),
            ])
            ->all();
    }

    /**
     * Pay out a finished mission. Returns the mission as it now stands, or null
     * when it is not one of today's, not finished, or already collected.
     */
    public function claim(User $user, string $key): ?array
    {
        $today = $this->today();

        return Cache::lock("daily-mission:{$user->id}", 10)->block(5, function () use ($user, $key, $today) {
            $mission = collect($this->missions($user, $today))->firstWhere('key', $key);

            if (!$mission || !$mission['done'] || $mission['claimed']) {
                return null;
            }

            DB::transaction(function () use ($user, $mission, $today) {
                DB::table('daily_mission_claims')->insert([
                    'user_id' => $user->id,
                    'mission_key' => $mission['key'],
                    'claimed_on' => $today->toDateString(),
                    'reward_tokens' => $mission['reward'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $user->awardTokens(
                    $mission['reward'],
                    'daily_bonus',
                    'Daily mission: ' . $mission['key'],
                    ['mission' => $mission['key'], 'mission_date' => $today->toDateString()]
                );
            });

            return array_merge($mission, ['claimed' => true]);
        });
    }

    // --------------------------------------------------------------- streak

    private function streak(User $user, CarbonImmutable $today, array $played): int
    {
        // Today not played yet does not break the run: it ends yesterday until midnight.
        $day = isset($played[$today->toDateString()]) ? $today : $today->subDay();
        $windowStart = $today->subDays(self::WINDOW_DAYS - 1);
        $count = 0;

        while ($count < self::MAX_STREAK_DAYS) {
            if ($day->lt($windowStart)) {
                // The run fills everything fetched so far: look further back.
                $windowEnd = $windowStart->subDay();
                $windowStart = $windowEnd->subDays(self::WINDOW_DAYS - 1);
                $played = $this->playedDays($user, $windowStart, $windowEnd);
            }

            if (!isset($played[$day->toDateString()])) {
                break;
            }

            $count++;
            $day = $day->subDay();
        }

        return $count;
    }

    /** Monday to Sunday of the current week. */
    private function week(CarbonImmutable $today, array $played): array
    {
        $monday = $today->startOfWeek(CarbonImmutable::MONDAY);
        $days = [];

        for ($i = 0; $i < 7; $i++) {
            $day = $monday->addDays($i);
            $date = $day->toDateString();
            $days[] = [
                'date' => $date,
                'weekday' => $i, // 0 = Monday
                'played' => isset($played[$date]),
                'is_today' => $day->equalTo($today),
                'is_future' => $day->gt($today),
            ];
        }

        return $days;
    }

    /**
     * Local dates in the range on which the player finished at least one game.
     *
     * @return array<string, true>
     */
    private function playedDays(User $user, CarbonImmutable $from, CarbonImmutable $to): array
    {
        [$start, $end] = [$this->toStored($from->startOfDay()), $this->toStored($to->addDay()->startOfDay())];

        $stamps = DB::table('rounds')
            ->where('user_id', $user->id)
            ->where('status', 'completed')
            ->where('completed_at', '>=', $start)
            ->where('completed_at', '<', $end)
            ->pluck('completed_at')
            ->merge(
                DB::table('multiplayer_participants')
                    ->where('user_id', $user->id)
                    ->where('completed_game', true)
                    ->where('finished_at', '>=', $start)
                    ->where('finished_at', '<', $end)
                    ->pluck('finished_at')
            );

        $days = [];
        foreach ($stamps as $stamp) {
            $days[CarbonImmutable::parse($stamp, config('app.timezone'))->setTimezone($this->timezone())->toDateString()] = true;
        }

        return $days;
    }

    // ------------------------------------------------------------- missions

    private function missions(User $user, CarbonImmutable $today): array
    {
        $progress = $this->todayProgress($user, $today);

        $claimed = DB::table('daily_mission_claims')
            ->where('user_id', $user->id)
            ->where('claimed_on', $today->toDateString())
            ->pluck('mission_key')
            ->flip();

        $missions = [];
        foreach ($this->todaysMissions($today) as $mission) {
            $value = min($progress[$mission['measure']] ?? 0, $mission['target']);
            $missions[] = [
                'key' => $mission['key'],
                'progress' => $value,
                'target' => $mission['target'],
                'reward' => $mission['reward'],
                'done' => $value >= $mission['target'],
                'claimed' => $claimed->has($mission['key']),
            ];
        }

        return $missions;
    }

    /**
     * One mission from each slot (solo, against others, stretch). The choice
     * turns over with the calendar so everyone has the same three on a given day.
     */
    private function todaysMissions(CarbonImmutable $today): array
    {
        $picked = [];
        foreach (config('games.daily_missions', []) as $slot => $options) {
            if ($options) {
                $picked[] = $options[($today->dayOfYear + $slot) % count($options)];
            }
        }

        return $picked;
    }

    private function todayProgress(User $user, CarbonImmutable $today): array
    {
        [$start, $end] = [$this->toStored($today->startOfDay()), $this->toStored($today->addDay()->startOfDay())];

        $rounds = DB::table('rounds')
            ->where('user_id', $user->id)
            ->where('status', 'completed')
            ->where('completed_at', '>=', $start)
            ->where('completed_at', '<', $end)
            ->get(['game_id', 'score']);

        $versus = DB::table('multiplayer_participants')
            ->where('user_id', $user->id)
            ->where('completed_game', true)
            ->where('finished_at', '>=', $start)
            ->where('finished_at', '<', $end)
            ->get(['final_rank']);

        return [
            'rounds' => $rounds->count(),
            'games' => $rounds->pluck('game_id')->unique()->count(),
            'versus' => $versus->count(),
            'wins' => $versus->where('final_rank', 1)->count(),
            'beat_best' => $this->beatOwnBest($user, $rounds, $start) ? 1 : 0,
        ];
    }

    /** True when one of today's scores is higher than anything the player had in that game before today. */
    private function beatOwnBest(User $user, $todayRounds, string $start): bool
    {
        if ($todayRounds->isEmpty()) {
            return false;
        }

        $todayBest = $todayRounds->groupBy('game_id')->map->max('score');

        $earlierBest = DB::table('rounds')
            ->where('user_id', $user->id)
            ->where('status', 'completed')
            ->where('completed_at', '<', $start)
            ->whereIn('game_id', $todayBest->keys())
            ->groupBy('game_id')
            ->selectRaw('game_id, MAX(score) as best')
            ->pluck('best', 'game_id');

        foreach ($todayBest as $gameId => $score) {
            // A first ever play has no earlier best to beat.
            if ($earlierBest->has($gameId) && $score > $earlierBest[$gameId]) {
                return true;
            }
        }

        return false;
    }

    // ----------------------------------------------------------------- time

    /** The player's calendar day, which is not the server's when the server runs on UTC. */
    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone())->startOfDay();
    }

    private function timezone(): string
    {
        return config('games.daily_timezone', 'Africa/Addis_Ababa');
    }

    /** A local moment as the string the database stores (the app timezone). */
    private function toStored(CarbonImmutable $moment): string
    {
        return $moment->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }
}
