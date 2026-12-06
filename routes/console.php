<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('subscriptions:expire')->everyMinute();

// Resolve timed-out turns and close abandoned rooms. Players' own apps settle
// most timeouts within seconds; this is the backstop when nobody is watching.
Schedule::command('multiplayer:sweep')->everyMinute()->withoutOverlapping(5);
