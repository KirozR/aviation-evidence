<?php

namespace App\Services\Claims;

use App\Models\Notification;
use App\Models\User;

class NotificationService
{
    /**
     * Send an immediate in-app notification.
     */
    public static function sendImmediate(
        int $userId,
        string $title,
        string $body,
        ?int $claimId = null,
        ?int $eocEventId = null
    ): Notification {
        return Notification::create([
            'user_id'     => $userId,
            'type'        => 'immediate',
            'title'       => $title,
            'body'        => $body,
            'claim_id'    => $claimId,
            'eoc_event_id' => $eocEventId,
        ]);
    }

    /**
     * Queue a notification for the daily digest.
     */
    public static function queueDigest(
        int $userId,
        string $title,
        string $body,
        ?int $claimId = null,
        ?int $eocEventId = null
    ): Notification {
        return Notification::create([
            'user_id'     => $userId,
            'type'        => 'digest',
            'title'       => $title,
            'body'        => $body,
            'claim_id'    => $claimId,
            'eoc_event_id' => $eocEventId,
        ]);
    }

    /**
     * Get unread notifications for a user.
     */
    public static function getUnread(int $userId): \Illuminate\Database\Eloquent\Collection
    {
        return Notification::where('user_id', $userId)
            ->whereNull('read_at')
            ->orderBy('created_at', 'desc')
            ->get();
    }

    /**
     * Get unread count for a user.
     */
    public static function getUnreadCount(int $userId): int
    {
        return Notification::where('user_id', $userId)
            ->whereNull('read_at')
            ->count();
    }

    /**
     * Mark all notifications as read for a user.
     */
    public static function markAllRead(int $userId): void
    {
        Notification::where('user_id', $userId)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }
}
