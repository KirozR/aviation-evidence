<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Migrated from the legacy App\Console\Kernel (not loaded by Laravel 13's
// bootstrap/app.php): retro-matching, daily digest and queue draining.
Schedule::command('retro-match')->everySixHours();
Schedule::command('send-digest')->dailyAt('08:00');
Schedule::command('queue:work --stop-when-empty')->everyMinute();
