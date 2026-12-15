<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\SendsInAppNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Tell an owner that Trust & Safety took down something they published
 * (publication, company page, message) and why. Posts, comments, jobs and
 * products have their own dedicated notifications.
 */
class ContentModeratedNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use SendsInAppNotification;

    public const ACTION_REMOVED = 'removed';

    public const ACTION_PAUSED = 'paused';

    /**
     * @param  string  $contentLabel  Human label, e.g. "publication", "company page", "message".
     */
    public function __construct(
        public string $contentType,
        public string $contentLabel,
        public ?string $title,
        public string $action = self::ACTION_REMOVED,
        public ?string $reason = null,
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
            'moderation_action' => $this->action,
            'content_type' => $this->contentType,
            'content_title' => $this->shortTitle(),
            'reason' => $this->cleanReason(),
            'action_url' => null,
            'message' => "has {$this->verb()} your {$this->subject()} because it goes against our Community Guidelines."
                .($this->cleanReason() !== null ? " Reason: {$this->cleanReason()}." : ''),
            'description' => $this->cleanReason() !== null ? "Reason: {$this->cleanReason()}" : null,
        ];
    }

    protected function pushTitle(): string
    {
        return 'Your '.$this->contentLabel.' was '.$this->verb();
    }

    protected function pushBody(): string
    {
        return ucfirst($this->subject()).'.'.($this->cleanReason() !== null ? " Reason: {$this->cleanReason()}" : '');
    }

    private function verb(): string
    {
        return $this->action === self::ACTION_PAUSED ? 'paused' : 'removed';
    }

    private function subject(): string
    {
        $title = $this->shortTitle();

        return $title !== null ? "{$this->contentLabel} \"{$title}\"" : $this->contentLabel;
    }

    private function shortTitle(): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $this->title)));

        return $text !== '' ? Str::limit($text, 60) : null;
    }

    private function cleanReason(): ?string
    {
        $reason = trim((string) $this->reason);

        return $reason !== '' ? $reason : null;
    }
}
