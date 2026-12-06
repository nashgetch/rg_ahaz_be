<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * One mutex per multiplayer room.
 *
 * Room state lives in a single JSON column that every action reads, mutates
 * and writes back, so two concurrent requests for the same room must never
 * interleave. Uses the cache store's atomic locks (database locally, Redis in
 * production), so it holds across PHP workers and app servers.
 */
class RoomLock
{
    /** Seconds before a lock held by a crashed request frees itself. */
    private const TTL_SECONDS = 15;

    public static function for(string $roomCode): Lock
    {
        return Cache::lock('mp-room:' . strtoupper($roomCode), self::TTL_SECONDS);
    }

    /**
     * Run $callback while holding the room lock, waiting up to $waitSeconds for it.
     *
     * @throws \Illuminate\Contracts\Cache\LockTimeoutException
     */
    public static function block(string $roomCode, Closure $callback, int $waitSeconds = 5): mixed
    {
        return self::for($roomCode)->block($waitSeconds, $callback);
    }

    /**
     * Run $callback only if the lock is free right now; returns false when it is not.
     */
    public static function attempt(string $roomCode, Closure $callback): mixed
    {
        return self::for($roomCode)->get($callback);
    }
}
