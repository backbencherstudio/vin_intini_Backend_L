<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\SendsInAppNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Tells administrators about a change to a member's sign-in details, such as
 * a confirmed email change. Stored with audience "admin", so it only shows in
 * the admin dashboard bell.
 */
class AdminAccountAlertNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use SendsInAppNotification;

    public const AUDIENCE = 'admin';

    public const KIND = 'account';

    public const EVENT_EMAIL_CHANGED = 'email_changed';

    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public string $event,
        public string $title,
        public string $body,
        public string $actionUrl,
        public array $details = [],
    ) {
        $this->afterCommit();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            ...$this->baseNotificationData($notifiable),
            'sender_name' => 'Account security',
            'audience' => self::AUDIENCE,
            'alert_kind' => self::KIND,
            'account_event' => $this->event,
            'title' => $this->title,
            'message' => $this->body,
            'is_high_priority' => false,
            'action_url' => $this->actionUrl,
            ...$this->details,
        ];
    }

    protected function pushTitle(): string
    {
        return $this->title;
    }

    protected function pushBody(): string
    {
        return $this->body;
    }
}
