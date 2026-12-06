<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * With SERVER_TIMING=true, every API response says where its time went, in a
 * Server-Timing header the browser's Network tab shows under "Timing":
 * total time in the app, time in the database and the number of queries.
 * Off by default; turn it on to find out why a live server is slow.
 */
class ServerTiming
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!config('app.server_timing')) {
            return $next($request);
        }

        $start = microtime(true);
        $queries = 0;
        $dbMs = 0.0;
        DB::listen(function ($query) use (&$queries, &$dbMs) {
            $queries++;
            $dbMs += $query->time;
        });

        $response = $next($request);

        $appMs = (microtime(true) - $start) * 1000;
        $response->headers->set('Server-Timing', sprintf(
            'app;dur=%.1f, db;dur=%.1f;desc="%d queries"',
            $appMs,
            $dbMs,
            $queries
        ));

        return $response;
    }
}
