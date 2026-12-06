<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('multiplayer-room-create', function (Request $request) {
            return Limit::perMinute(8)->by((string) ($request->user()?->id ?: $request->ip()));
        });

        // Generous for real play (status refetches after every event), tight
        // enough to stop brute-force guessing and request floods.
        RateLimiter::for('multiplayer-actions', function (Request $request) {
            return Limit::perMinute(240)->by((string) ($request->user()?->id ?: $request->ip()));
        });
    }
}
