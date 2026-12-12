<?php

namespace App\Console\Commands;

use App\Models\EocEvent;
use App\Services\Claims\RetroMatchingService;
use Illuminate\Console\Command;

class RetroMatchCommand extends Command
{
    protected $signature = 'retro-match {--event= : Specific EOC event ID to process}';
    protected $description = 'Run retro-matching: find open claims affected by EOC events';

    public function handle(RetroMatchingService $service): int
    {
        if ($this->option('event')) {
            $event = EocEvent::find($this->option('event'));
            if (!$event) {
                $this->error("EOC event not found.");
                return 1;
            }
            $affected = $service->processEvent($event);
            $this->info("Processed event #{$event->id}: " . count($affected) . " claims affected.");
        } else {
            // Process all events from the last 7 days
            $events = EocEvent::where('created_at', '>=', now()->subDays(7))->get();
            $total = 0;
            foreach ($events as $event) {
                $affected = $service->processEvent($event);
                $total += count($affected);
            }
            $this->info("Processed " . $events->count() . " events: {$total} claims affected.");
        }

        return 0;
    }
}
