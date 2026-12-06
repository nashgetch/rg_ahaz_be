<?php

declare(strict_types=1);

namespace App\Support;

use function Illuminate\Support\defer;

/**
 * Live updates are sent after the player's response, not during it.
 *
 * Every game event here broadcasts immediately (ShouldBroadcastNow): the
 * server makes an HTTP call to the websocket server (Reverb). Done inside the
 * request, a player waits for that call on every move, and a slow or
 * unreachable websocket server makes every move slow. Deferred, the response
 * goes out first and the broadcast follows a moment later on the same worker.
 *
 * Under PHP-FPM the response is already delivered when deferred work runs
 * (fastcgi_finish_request); from a console command it runs as the command ends.
 */
final class Broadcasts
{
    public static function later(object $event): void
    {
        defer(function () use ($event) {
            try {
                broadcast($event);
            } catch (\Throwable $e) {
                // The change is saved; clients also resync when they reconnect.
                report($e);
            }
        }, always: true);
    }
}
