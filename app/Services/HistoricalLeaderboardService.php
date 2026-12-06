<?php

namespace App\Services;

use App\Models\Game;
use App\Models\Leaderboard;
use App\Models\YearlyLeaderboard;
use App\Models\GamePeriodStats;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class HistoricalLeaderboardService
{
    /** How long read endpoints may serve a cached board, in seconds. */
    public const BOARD_CACHE_SECONDS = 30;

    /**
     * Record one finished round on the live, monthly and yearly boards.
     *
     * Each board row is changed by a single atomic UPDATE (no read-then-write),
     * and a short per-player lock makes "first score for this game" safe when
     * two rounds finish at the same moment.
     *
     * $playedAt lets a rebuild file old rounds under the period they were
     * actually played in; live play leaves it null.
     */
    public function updateLeaderboards(User $user, Game $game, int $score, array $metadata = [], ?Carbon $playedAt = null): void
    {
        $at = $playedAt ?? now();
        $score = max(0, $score);
        $monthKey = $at->format('Ym'); // 202501
        $year = (int) $at->format('Y');

        Cache::lock("leaderboard-write:{$user->id}:{$game->id}", 10)->block(5, function () use ($user, $game, $score, $at, $monthKey, $year) {
            DB::transaction(function () use ($user, $game, $score, $at, $monthKey, $year) {
                $this->recordScore(
                    Leaderboard::query()->where('period_type', 'current'),
                    ['user_id' => $user->id, 'game_id' => $game->id, 'period_type' => 'current', 'period_key' => null],
                    $score,
                    $at
                );

                $this->recordScore(
                    Leaderboard::query()->where('period_type', 'monthly')->where('period_key', $monthKey),
                    ['user_id' => $user->id, 'game_id' => $game->id, 'period_type' => 'monthly', 'period_key' => $monthKey],
                    $score,
                    $at
                );

                $this->recordScore(
                    YearlyLeaderboard::query()->where('year', $year),
                    ['user_id' => $user->id, 'game_id' => $game->id, 'year' => $year, 'first_played_at' => $at],
                    $score,
                    $at
                );
            });
        });

        // Period summaries only list which months/years exist; refresh them at
        // most once a minute per game instead of on every finished round.
        if (Cache::add("leaderboards:period-stats-fresh:{$game->id}:{$monthKey}", true, 60)) {
            $this->updateMonthlyStats($game, $monthKey);
            $this->updateYearlyStats($game, (string) $year);
        }

        $this->forgetPlayerCaches($user, $game);
    }

    /**
     * Add one score to a board row, creating the row on the player's first play.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $scope   identifies the board (period)
     * @param  array  $identity  attributes for a new row; must include user_id and game_id
     */
    private function recordScore($scope, array $identity, int $score, Carbon $at): void
    {
        // The average is assigned first so that it is computed from the stored
        // totals on every database (MySQL applies SET clauses left to right).
        $updated = (clone $scope)
            ->where('user_id', $identity['user_id'])
            ->where('game_id', $identity['game_id'])
            ->toBase()
            ->update([
                'average_score' => DB::raw('ROUND((total_score + ' . $score . ') * 1.0 / (total_plays + 1), 2)'),
                'best_score' => DB::raw('CASE WHEN best_score < ' . $score . ' THEN ' . $score . ' ELSE best_score END'),
                'total_score' => DB::raw('total_score + ' . $score),
                'total_plays' => DB::raw('total_plays + 1'),
                'last_played_at' => $at,
                'updated_at' => now(),
            ]);

        if ($updated === 0) {
            $scope->getModel()->newQuery()->create($identity + [
                'best_score' => $score,
                'average_score' => $score,
                'total_score' => $score,
                'total_plays' => 1,
                'last_played_at' => $at,
            ]);
        }
    }

    /**
     * Recompute the summary rows for one game and month (and its year) now.
     */
    public function refreshPeriodStats(Game $game, string $monthKey): void
    {
        $this->updateMonthlyStats($game, $monthKey);
        $this->updateYearlyStats($game, substr($monthKey, 0, 4));
    }

    /**
     * Update monthly statistics
     */
    private function updateMonthlyStats(Game $game, string $monthKey): void
    {
        $startOfMonth = Carbon::createFromFormat('Ym', $monthKey)->startOfMonth();
        $endOfMonth = Carbon::createFromFormat('Ym', $monthKey)->endOfMonth();

        $stats = Leaderboard::monthly($monthKey)
            ->where('game_id', $game->id)
            ->selectRaw('
                COUNT(*) as total_players,
                SUM(total_plays) as total_plays,
                AVG(average_score) as average_score,
                MAX(best_score) as highest_score,
                MIN(best_score) as lowest_score
            ')
            ->first();

        GamePeriodStats::updateOrCreate(
            [
                'game_id' => $game->id,
                'period_type' => 'monthly',
                'period_key' => $monthKey
            ],
            [
                'total_players' => $stats->total_players ?? 0,
                'total_plays' => $stats->total_plays ?? 0,
                'average_score' => round($stats->average_score ?? 0, 2),
                'highest_score' => $stats->highest_score ?? 0,
                'lowest_score' => $stats->lowest_score ?? 0,
                'period_start' => $startOfMonth,
                'period_end' => $endOfMonth
            ]
        );
    }

    /**
     * Update yearly statistics
     */
    private function updateYearlyStats(Game $game, string $yearKey): void
    {
        $startOfYear = Carbon::createFromFormat('Y', $yearKey)->startOfYear();
        $endOfYear = Carbon::createFromFormat('Y', $yearKey)->endOfYear();

        $stats = YearlyLeaderboard::where('game_id', $game->id)
            ->where('year', (int)$yearKey)
            ->selectRaw('
                COUNT(*) as total_players,
                SUM(total_plays) as total_plays,
                AVG(average_score) as average_score,
                MAX(best_score) as highest_score,
                MIN(best_score) as lowest_score
            ')
            ->first();

        GamePeriodStats::updateOrCreate(
            [
                'game_id' => $game->id,
                'period_type' => 'yearly',
                'period_key' => $yearKey
            ],
            [
                'total_players' => $stats->total_players ?? 0,
                'total_plays' => $stats->total_plays ?? 0,
                'average_score' => round($stats->average_score ?? 0, 2),
                'highest_score' => $stats->highest_score ?? 0,
                'lowest_score' => $stats->lowest_score ?? 0,
                'period_start' => $startOfYear,
                'period_end' => $endOfYear
            ]
        );
    }

    /**
     * Get the leaderboard for one month.
     */
    public function getMonthlyLeaderboard(Game $game, string $monthKey, int $limit = 100): array
    {
        return Leaderboard::monthly($monthKey)
            ->where('game_id', $game->id)
            ->with('user:id,name,level,avatar')
            ->orderBy('average_score', 'desc')
            ->orderBy('best_score', 'desc')
            ->limit($limit)
            ->get()
            ->filter(fn ($entry) => $entry->user !== null)
            ->values()
            ->map(function ($entry, $index) {
                return [
                    'rank' => $index + 1,
                    'user' => [
                        'id' => $entry->user->id,
                        'name' => $entry->user->name,
                        'level' => $entry->user->level,
                        'avatar' => $entry->user->avatar
                    ],
                    'best_score' => $entry->best_score,
                    'average_score' => (float)$entry->average_score,
                    'total_score' => $entry->total_score,
                    'total_plays' => $entry->total_plays,
                    'last_played_at' => $entry->last_played_at
                ];
            })
            ->toArray();
    }

    /**
     * Get yearly leaderboard
     */
    public function getYearlyLeaderboard(Game $game, int $year, int $limit = 100): array
    {
        return YearlyLeaderboard::where('game_id', $game->id)
            ->where('year', $year)
            ->with('user:id,name,level,avatar')
            ->orderBy('average_score', 'desc')
            ->orderBy('best_score', 'desc')
            ->limit($limit)
            ->get()
            ->filter(fn ($entry) => $entry->user !== null)
            ->values()
            ->map(function ($entry, $index) {
                return [
                    'rank' => $index + 1,
                    'user' => [
                        'id' => $entry->user->id,
                        'name' => $entry->user->name,
                        'level' => $entry->user->level,
                        'avatar' => $entry->user->avatar
                    ],
                    'best_score' => $entry->best_score,
                    'average_score' => (float)$entry->average_score,
                    'total_score' => $entry->total_score,
                    'total_plays' => $entry->total_plays,
                    'first_played_at' => $entry->first_played_at,
                    'last_played_at' => $entry->last_played_at
                ];
            })
            ->toArray();
    }

    /**
     * Get available monthly leaderboards
     */
    public function getAvailableMonths(?Game $game = null): array
    {
        $query = GamePeriodStats::where('period_type', 'monthly');
        
        if ($game) {
            $query->where('game_id', $game->id);
        }

        return $query->orderBy('period_key', 'desc')
            ->get()
            ->map(function ($stat) {
                $date = Carbon::createFromFormat('Ym', $stat->period_key);
                return [
                    'key' => $stat->period_key,
                    'label' => $date->format('F Y'),
                    'month' => $date->month,
                    'year' => $date->year,
                    'total_players' => $stat->total_players,
                    'total_plays' => $stat->total_plays
                ];
            })
            ->toArray();
    }

    /**
     * Get available yearly leaderboards
     */
    public function getAvailableYears(?Game $game = null): array
    {
        $query = GamePeriodStats::where('period_type', 'yearly');
        
        if ($game) {
            $query->where('game_id', $game->id);
        }

        return $query->orderBy('period_key', 'desc')
            ->get()
            ->map(function ($stat) {
                return [
                    'key' => $stat->period_key,
                    'label' => $stat->period_key,
                    'year' => (int)$stat->period_key,
                    'total_players' => $stat->total_players,
                    'total_plays' => $stat->total_plays
                ];
            })
            ->toArray();
    }

    /**
     * Drop the caches that belong to this player so their own numbers are
     * fresh right after a round. Shared boards are not invalidated per round:
     * they expire on a short TTL (BOARD_CACHE_SECONDS), which keeps a busy
     * game from recomputing its board on every finished round and avoids
     * scanning the cache store for key patterns.
     */
    private function forgetPlayerCaches(User $user, Game $game): void
    {
        Cache::forget("leaderboards:stats:user:{$user->id}");
        Cache::forget("leaderboards:share:user:{$user->id}");
        Cache::forget("leaderboards:player_stats:user:{$user->id}");
        Cache::forget("leaderboards_v2:rank:user:{$user->id}:game:{$game->id}:current:");
        Cache::forget("user_badge_{$user->id}");
        Cache::forget("user_badge_{$user->id}_{$game->slug}");
    }
}
