<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\SendsInAppNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Tell a member the result of their appeal against a moderation decision.
 */
class AppealDecidedNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use SendsInAppNotification;

    public function __construct(
        public int $appealId,
        public int $postId,
        public bool $approved,
        public ?string $note = null,
    ) {
        $this->afterCommit();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $note = trim((string) $this->note);

        return [
            ...$this->baseNotificationData($notifiable),
            'appeal_id' => $this->appealId,
            'post_id' => $this->postId,
            'appeal_outcome' => $this->approved ? 'approved' : 'rejected',
            'action_url' => $this->approved ? "/mu/post/{$this->postId}" : '/mu/moderated-posts',
            'message' => $this->approved
                ? 'reviewed your appeal and restored your post. Sorry for the trouble.'
                : 'reviewed your appeal. The original decision stays in place.',
            'description' => $note !== '' ? $note : null,
        ];
    }

    protected function pushTitle(): string
    {
        return $this->approved ? 'Your appeal was approved' : 'Your appeal was reviewed';
    }

    protected function pushBody(): string
    {
        return $this->approved ? 'Your post is visible again.' : 'The original decision stays in place.';
    }
}
