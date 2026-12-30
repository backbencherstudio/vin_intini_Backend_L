<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\SendsInAppNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Weekly "Your profile was viewed by N people last week" (Monday to Sunday), like LinkedIn's digest.
 */
class ProfileViewsDigestNotification extends Notification implements ShouldQueue
{
    use Queueable, SendsInAppNotification;

    public function __construct(public int $viewerCount) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            ...$this->baseNotificationData($notifiable),
            'sender_name' => 'Profile views',
            'viewer_count' => $this->viewerCount,
            'message' => $this->pushBody(),
            'action_url' => '/mu/profile-viewers',
        ];
    }

    protected function pushTitle(): string
    {
        return 'Your profile views last week';
    }

    protected function pushBody(): string
    {
        $people = $this->viewerCount === 1 ? '1 person' : "{$this->viewerCount} people";

        return "Your profile was viewed by {$people} last week.";
    }
}
