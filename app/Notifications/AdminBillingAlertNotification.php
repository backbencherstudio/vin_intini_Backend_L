<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\SendsInAppNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Tells administrators about a subscription change that matters to the business: a new
 * subscriber, a cancellation, a failed renewal, a refund or an ended subscription.
 * Stored with audience "admin", so it only shows in the admin dashboard bell.
 */
class AdminBillingAlertNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use SendsInAppNotification;

    public const AUDIENCE = 'admin';

    public const KIND = 'billing';

    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public string $event,
        public string $title,
        public string $body,
        public string $actionUrl,
        public bool $isHighPriority = false,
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
            'sender_name' => 'Billing',
            'audience' => self::AUDIENCE,
            'alert_kind' => self::KIND,
            'billing_event' => $this->event,
            'title' => $this->title,
            'message' => $this->body,
            'is_high_priority' => $this->isHighPriority,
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
