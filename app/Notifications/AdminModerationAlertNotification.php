<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\SendsInAppNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Tells the Trust & Safety team that something needs a decision: a new
 * report, or an appeal against a takedown. Stored with audience "admin" so
 * it only shows in the admin dashboard bell, never in the member center.
 */
class AdminModerationAlertNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use SendsInAppNotification;

    public const AUDIENCE = 'admin';

    public const KIND_REPORT = 'report';

    public const KIND_APPEAL = 'appeal';

    /**
     * @param  array<string, mixed>  $details  Kind-specific fields (report_id, appeal_id, reason, ...).
     */
    public function __construct(
        public string $kind,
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
            'sender_name' => 'Trust & Safety',
            'audience' => self::AUDIENCE,
            'alert_kind' => $this->kind,
            'title' => $this->title,
            'message' => $this->body,
            'is_high_priority' => $this->isHighPriority,
            'action_url' => $this->actionUrl,
            ...$this->details,
        ];
    }

    protected function pushTitle(): string
    {
        return $this->isHighPriority ? 'High priority: '.$this->title : $this->title;
    }

    protected function pushBody(): string
    {
        return $this->body;
    }
}
