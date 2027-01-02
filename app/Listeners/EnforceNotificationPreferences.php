<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\User;
use App\Services\Notifications\NotificationPreferences;
use Illuminate\Notifications\Events\NotificationSending;

/**
 * Applies the member's notification settings to every notification, on every channel,
 * right before it is sent (also for queued notifications). Returning false cancels that
 * channel only; returning null lets other listeners run.
 */
class EnforceNotificationPreferences
{
    public function __construct(private readonly NotificationPreferences $preferences) {}

    public function handle(NotificationSending $event): ?bool
    {
        if (! $event->notifiable instanceof User) {
            return null;
        }

        return $this->preferences->allows($event->notifiable, $event->notification, (string) $event->channel)
            ? null
            : false;
    }
}
