<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\ChecksBroadcastConfig;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use NotificationChannels\Fcm\FcmChannel;
use NotificationChannels\Fcm\FcmMessage;
use NotificationChannels\Fcm\Resources\Notification as FcmNotification;

/**
 * Tell a user that Trust & Safety removed one of their comments or replies.
 *
 * Built from scalar values because the comment no longer exists when this is sent.
 */
class CommentModeratedNotification extends Notification implements ShouldQueue
{
    use ChecksBroadcastConfig;
    use Queueable;

    public function __construct(
        public string $kind,
        public ?string $body,
        public ?int $postId,
        public bool $postIsVisible,
        public ?string $reason = null,
    ) {
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if ($this->hasValidBroadcastConfig()) {
            $channels[] = 'broadcast';
        }

        if ($this->canSendFcm($notifiable)) {
            $channels[] = FcmChannel::class;
        }

        return $channels;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'post_id' => $this->postId,
            'moderation_action' => 'comment_removed',
            'comment_kind' => $this->kind,
            'comment_excerpt' => $this->excerpt(),
            'reason' => $this->reason,
            'sender_name' => 'Mind Unite Team',
            'sender_username' => null,
            'sender_profile_image_url' => null,
            'action_url' => $this->postIsVisible && $this->postId ? "/mu/post/{$this->postId}" : null,
            'message' => "has removed your {$this->label()} because it goes against our Community Guidelines."
                .($this->hasReason() ? " Reason: {$this->reason}." : ''),
            'description' => $this->hasReason() ? "Reason: {$this->reason}" : null,
            'type' => class_basename(self::class),
            'unread_count' => method_exists($notifiable, 'unreadNotifications')
                ? (int) $notifiable->unreadNotifications()->count() + 1
                : 1,
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        $title = $this->kind === 'reply' ? 'Your reply was removed' : 'Your comment was removed';
        $body = ucfirst($this->label()).'.'.($this->hasReason() ? " Reason: {$this->reason}" : '');

        return FcmMessage::create()
            ->notification(FcmNotification::create()->title($title)->body($body))
            ->data([
                'post_id' => (string) ($this->postId ?? ''),
                'moderation_action' => 'comment_removed',
                'type' => class_basename(self::class),
            ]);
    }

    /**
     * e.g. `comment "Great point!"` or `reply with a photo`.
     */
    private function label(): string
    {
        $excerpt = $this->excerpt();

        return $excerpt !== null ? "{$this->kind} \"{$excerpt}\"" : "{$this->kind} with a photo";
    }

    private function excerpt(): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $this->body)));

        return $text !== '' ? Str::limit($text, 60) : null;
    }

    private function hasReason(): bool
    {
        return $this->reason !== null && trim($this->reason) !== '';
    }
}
