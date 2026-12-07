<?php

namespace App\Console\Commands;

use App\Events\RoomStateChanged;
use App\Http\Controllers\Api\MultiplayerCodeBreakerController;
use App\Http\Controllers\Api\MultiplayerCrazyController;
use App\Http\Controllers\Api\GameRoomController;
use App\Multiplayer\GameRegistry;
use App\Models\MultiplayerRoom;
use App\Support\RoomLock;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;

/**
 * Keeps multiplayer rooms moving when no client is around to do it:
 *  - resolves expired turns and game clocks (the backstop for the lazy check
 *    that runs when a player's app refreshes),
 *  - closes waiting rooms nobody has touched, refunding fees and stakes,
 *  - closes games that have run far past any sane length.
 *
 * Scheduled every minute; safe to run concurrently with live play because
 * every room is handled under its own lock.
 */
class SweepMultiplayerRooms extends Command
{
    protected $signature = 'multiplayer:sweep';
    protected $description = 'Resolve timed-out turns and close abandoned multiplayer rooms';

    public function handle(): int
    {
        $gathered = $this->startGatheredRooms();
        $timedOut = $this->resolveTimeouts();
        $closed = $this->closeAbandonedRooms();
        if ($gathered) {
            $this->info("Gathered rooms started: {$gathered}.");
        }

        $this->info("Timeouts resolved: {$timedOut}. Rooms closed: {$closed}.");

        return self::SUCCESS;
    }

    /** Quick-match races whose gathering countdown ran out while nobody was looking. */
    private function startGatheredRooms(): int
    {
        $started = 0;

        MultiplayerRoom::query()
            ->where('status', 'waiting')
            ->whereNotNull('game_config->gather_until')
            ->chunkById(200, function ($rooms) use (&$started) {
                foreach ($rooms as $room) {
                    $didStart = $this->withRoom($room, fn ($fresh) => $fresh->startIfGathered());
                    if ($didStart) {
                        RoomStateChanged::send($room->room_code, 'start');
                        $started++;
                    }
                }
            });

        return $started;
    }

    private function resolveTimeouts(): int
    {
        $resolved = 0;

        MultiplayerRoom::query()
            ->where('status', 'in_progress')
            ->with('game:id,slug,title,token_cost')
            ->chunkById(200, function ($rooms) use (&$resolved) {
                foreach ($rooms as $room) {
                    $controller = match ($room->game?->slug) {
                        'crazy' => app(MultiplayerCrazyController::class),
                        'codebreaker' => app(MultiplayerCodeBreakerController::class),
                        default => GameRegistry::has($room->game?->slug) ? app(GameRoomController::class) : null,
                    };

                    if (!$controller) {
                        continue;
                    }

                    $changed = $this->withRoom($room, fn ($fresh) => $controller->enforceTimeouts($fresh));
                    $resolved += $changed ? 1 : 0;
                }
            });

        return $resolved;
    }

    private function closeAbandonedRooms(): int
    {
        $idleBefore = now()->subMinutes((int) config('games.multiplayer.idle_room_minutes', 30));
        $startedBefore = now()->subMinutes((int) config('games.multiplayer.max_game_minutes', 90));
        $closed = 0;

        MultiplayerRoom::query()
            ->where(function ($query) use ($idleBefore, $startedBefore) {
                $query->where(fn ($q) => $q->where('status', 'waiting')->where('updated_at', '<', $idleBefore))
                    ->orWhere(fn ($q) => $q->whereIn('status', ['starting', 'in_progress'])->where('started_at', '<', $startedBefore));
            })
            ->with('game:id,slug,title,token_cost')
            ->chunkById(200, function ($rooms) use (&$closed, $idleBefore, $startedBefore) {
                foreach ($rooms as $room) {
                    $done = $this->withRoom($room, function ($fresh) use ($idleBefore, $startedBefore) {
                        // Re-check under the lock: someone may have just acted.
                        $stillIdle = $fresh->status === 'waiting' && $fresh->updated_at->lt($idleBefore);
                        $overdue = in_array($fresh->status, ['starting', 'in_progress'], true)
                            && $fresh->started_at && $fresh->started_at->lt($startedBefore);

                        if (!$stillIdle && !$overdue) {
                            return false;
                        }

                        $this->cancelAndRefund($fresh);

                        return true;
                    });

                    if ($done) {
                        $closed++;
                        RoomStateChanged::send($room->room_code, 'room_closed');
                    }
                }
            });

        return $closed;
    }

    /**
     * Close a room that produced no result: every stake is released and every
     * entry fee that was paid is given back.
     */
    private function cancelAndRefund(MultiplayerRoom $room): void
    {
        DB::transaction(function () use ($room) {
            $entryFee = (int) ($room->game?->token_cost ?? 0);

            foreach ($room->participants()->with('user')->get() as $participant) {
                $user = $participant->user;
                if (!$user) {
                    continue;
                }

                $stake = (float) ($participant->locked_tokens ?? 0);
                if ($stake > 0) {
                    $user->unlockTokensFromBet($stake);
                }

                $paidEntryFee = in_array($participant->status, ['ready', 'playing'], true);
                if ($paidEntryFee && $entryFee > 0) {
                    $user->awardTokens($entryFee, 'refund', "Multiplayer {$room->game->title} - room closed, entry fee refunded", [
                        'room_code' => $room->room_code,
                    ]);
                }

                $participant->update(['locked_tokens' => 0, 'bet_amount' => 0, 'status' => 'finished', 'finished_at' => now()]);
            }

            $room->update([
                'status' => 'cancelled',
                'completed_at' => now(),
                'has_active_bets' => false,
                'total_bet_pool' => 0,
            ]);
        });
    }

    /**
     * Run $work on a fresh copy of the room while holding its lock. A room
     * that is busy right now is simply left for the next sweep.
     */
    private function withRoom(MultiplayerRoom $room, callable $work): bool
    {
        try {
            return (bool) RoomLock::block($room->room_code, function () use ($room, $work) {
                $fresh = MultiplayerRoom::with('game:id,slug,title,token_cost')->find($room->id);

                return $fresh ? $work($fresh) : false;
            }, 2);
        } catch (LockTimeoutException) {
            return false;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }
}
