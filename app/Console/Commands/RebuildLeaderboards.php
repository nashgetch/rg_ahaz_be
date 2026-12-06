<?php

namespace App\Console\Commands;

use App\Models\GamePeriodStats;
use App\Models\Leaderboard;
use App\Models\Round;
use App\Models\YearlyLeaderboard;
use App\Services\HistoricalLeaderboardService;
use Illuminate\Console\Command;

class RebuildLeaderboards extends Command
{
    protected $signature = 'leaderboards:rebuild {--force : Skip the confirmation prompt}';
    protected $description = 'Clear all leaderboards and rebuild them from completed, unflagged rounds';

    public function handle(HistoricalLeaderboardService $service): int
    {
        if (!$this->option('force') && !$this->confirm('This deletes every leaderboard row and rebuilds from rounds. Continue?')) {
            return self::SUCCESS;
        }

        // Start from empty boards, otherwise every round would be counted twice.
        Leaderboard::query()->delete();
        YearlyLeaderboard::query()->delete();
        GamePeriodStats::query()->delete();

        $query = Round::query()
            ->whereNotNull('completed_at')
            ->where(fn ($q) => $q->where('is_flagged', false)->orWhereNull('is_flagged'))
            ->with(['user', 'game']);

        $bar = $this->output->createProgressBar($query->count());
        $bar->start();

        $periods = [];

        $query->chunkById(500, function ($rounds) use ($service, $bar, &$periods) {
            foreach ($rounds as $round) {
                if ($round->user && $round->game) {
                    // File each round under the month and year it was played in.
                    $service->updateLeaderboards($round->user, $round->game, (int) $round->score, [], $round->completed_at);
                    $periods[$round->game_id . ':' . $round->completed_at->format('Ym')] = [$round->game, $round->completed_at->format('Ym')];
                }
                $bar->advance();
            }
        });

        foreach ($periods as [$game, $monthKey]) {
            $service->refreshPeriodStats($game, $monthKey);
        }

        $bar->finish();
        $this->newLine();
        $this->info('Leaderboards rebuilt successfully!');

        return self::SUCCESS;
    }
}
