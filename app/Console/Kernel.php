<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    protected function schedule(Schedule $schedule): void
    {
        // Retro-match: scan for new EOC events affecting open claims — every 6 hours
        $schedule->command('retro-match')->everySixHours();

        // Daily digest: send pending notifications — 08:00 UTC
        $schedule->command('send-digest')->dailyAt('08:00');

        // Process queued jobs
        $schedule->command('queue:work --stop-when-empty')->everyMinute();
    }

    protected function commands(): void
    {
        $this->load(__DIR__ . '/Commands');
        require base_path('routes/console.php');
    }
}
