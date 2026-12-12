<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Services\Claims\NotificationService;
use Illuminate\Console\Command;

class SendDigestCommand extends Command
{
    protected $signature = 'send-digest';
    protected $description = 'Send daily digest of pending notifications to users';

    public function handle(): int
    {
        // Group unread digest notifications by user
        $users = \App\Models\User::where('is_active', true)->get();

        foreach ($users as $user) {
            $digests = Notification::where('user_id', $user->id)
                ->where('type', 'digest')
                ->whereNull('read_at')
                ->get();

            if ($digests->isEmpty()) {
                continue;
            }

            $count = $digests->count();
            $titles = $digests->pluck('title')->unique()->take(5)->implode(', ');

            // In v1, we just log the digest (in-app bell shows count)
            // Future: send email via Mail facade
            $this->info("Digest for {$user->email}: {$count} items — {$titles}");

            // Mark as delivered (but keep unread for in-app bell)
            // In v2, this would send an email and mark delivered
        }

        return 0;
    }
}
