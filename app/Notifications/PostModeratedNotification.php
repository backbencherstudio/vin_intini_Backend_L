<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Post;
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
 * Tell a post author that Trust & Safety hid, restored, or removed their post.
 *
 * Built from a snapshot rather than the Post model so it still renders after
 * the post row (and its media) has been permanently deleted.
 */
class PostModeratedNotification extends Notification implements ShouldQueue
{
    use ChecksBroadcastConfig;
    use Queueable;

    public const ACTION_HIDDEN = 'hidden';

    public const ACTION_RESTORED = 'restored';

    public const ACTION_DELETED = 'deleted';

    public const ACTION_SETTINGS_CHANGED = 'settings_changed';

    private const VISIBILITY_LABELS = [
        'public' => 'Public',
        'connections' => 'Connections only',
        'groups' => 'Group members',
        'followers' => 'Followers only',
        'private' => 'Only you',
    ];

    private const COMMENT_PHRASES = [
        'anyone' => 'anyone can now comment',
        'connections' => 'only connections can now comment',
        'no_one' => 'comments are now turned off',
    ];

    /**
     * @param  array{
     *     excerpt?: string|null,
     *     thumbnail_url?: string|null,
     *     media_count?: int,
     *     media_kind?: string|null,
     *     post_type?: string,
     *     context_name?: string|null,
     *     created_at?: string|null,
     *     created_at_formatted?: string|null
     * }  $snapshot
     * @param  array<string, array{from: mixed, to: mixed}>  $changes  Setting changes for ACTION_SETTINGS_CHANGED.
     */
    public function __construct(
        public int $postId,
        public string $action,
        public array $snapshot = [],
        public ?string $reason = null,
        public array $changes = [],
    ) {
        $this->afterCommit();
    }

    /**
     * Capture what the author needs to recognise the post.
     *
     * @return array<string, mixed>
     */
    public static function snapshotFor(Post $post, bool $includeThumbnail = true): array
    {
        $post->loadMissing(['media', 'industryLink.industry', 'groups']);

        $firstImage = $post->media->firstWhere('type', 'image');
        $hasVideo = $post->media->contains('type', 'video');
        $excerpt = $post->plainTextExcerpt(140);
        $postType = $post->postType();

        return [
            'excerpt' => $excerpt !== '' ? $excerpt : null,
            'thumbnail_url' => $includeThumbnail ? $firstImage?->url : null,
            'media_count' => $post->media->count(),
            'media_kind' => $hasVideo ? 'video' : ($firstImage ? 'photo' : null),
            'post_type' => $postType,
            'context_name' => match ($postType) {
                'company' => $post->industryLink?->industry?->name,
                'group' => $post->groups->first()?->name,
                default => null,
            },
            'created_at' => $post->created_at?->toIso8601String(),
            'created_at_formatted' => $post->created_at?->format('M d, Y'),
        ];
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
        $postLabel = $this->postLabel();

        return [
            'post_id' => $this->postId,
            'moderation_action' => $this->action,
            'reason' => $this->reason,
            'post_preview' => [
                'excerpt' => $this->snapshot['excerpt'] ?? null,
                'thumbnail_url' => $this->snapshot['thumbnail_url'] ?? null,
                'media_count' => (int) ($this->snapshot['media_count'] ?? 0),
                'media_kind' => $this->snapshot['media_kind'] ?? null,
                'post_type' => $this->snapshot['post_type'] ?? 'user',
                'context_name' => $this->snapshot['context_name'] ?? null,
                'created_at' => $this->snapshot['created_at'] ?? null,
                'created_at_formatted' => $this->snapshot['created_at_formatted'] ?? null,
            ],
            'sender_name' => 'Mind Unite Team',
            'sender_username' => null,
            'sender_profile_image_url' => null,
            'changes' => $this->changes !== [] ? $this->changes : null,
            'action_url' => match ($this->action) {
                self::ACTION_RESTORED, self::ACTION_SETTINGS_CHANGED => "/mu/post/{$this->postId}",
                self::ACTION_HIDDEN => "/mu/moderated-posts?post={$this->postId}",
                default => null,
            },
            'message' => match ($this->action) {
                self::ACTION_HIDDEN => "has hidden your {$postLabel} because it goes against our Community Guidelines.",
                self::ACTION_RESTORED => "has restored your {$postLabel}. It is visible again.",
                self::ACTION_SETTINGS_CHANGED => "has updated your {$postLabel}: {$this->changesSummary()}.",
                default => "has removed your {$postLabel} because it goes against our Community Guidelines.",
            },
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
        $title = match ($this->action) {
            self::ACTION_HIDDEN => 'Your post was hidden',
            self::ACTION_RESTORED => 'Your post was restored',
            self::ACTION_SETTINGS_CHANGED => 'Your post settings were updated',
            default => 'Your post was removed',
        };

        $body = $this->action === self::ACTION_SETTINGS_CHANGED
            ? ucfirst($this->changesSummary()).'.'
            : ucfirst($this->postLabel()).'.';
        $body .= $this->hasReason() ? " Reason: {$this->reason}" : '';

        return FcmMessage::create()
            ->notification(FcmNotification::create()->title($title)->body($body))
            ->data([
                'post_id' => (string) $this->postId,
                'moderation_action' => $this->action,
                'type' => class_basename(self::class),
            ]);
    }

    /**
     * Human-readable way to identify the post, e.g. `post "Hello world"` or
     * `photo post from Dec 07, 2026 on Acme Neuro`.
     */
    private function postLabel(): string
    {
        $excerpt = trim((string) ($this->snapshot['excerpt'] ?? ''));
        $kind = $this->snapshot['media_kind'] ?? null;
        $date = $this->snapshot['created_at_formatted'] ?? null;
        $context = $this->snapshot['context_name'] ?? null;
        $postType = $this->snapshot['post_type'] ?? 'user';

        $label = $excerpt !== ''
            ? 'post "'.Str::limit($excerpt, 60).'"'
            : trim(($kind ? "{$kind} " : '').'post'.($date ? " from {$date}" : ''));

        if ($context) {
            $label .= $postType === 'company' ? " on {$context}" : " in {$context}";
        }

        return $label;
    }

    /**
     * e.g. `comments are now turned off and the audience is now Connections only`.
     */
    private function changesSummary(): string
    {
        $parts = [];

        if (isset($this->changes['who_can_comment'])) {
            $to = (string) $this->changes['who_can_comment']['to'];
            $parts[] = self::COMMENT_PHRASES[$to] ?? 'comment permissions were changed';
        }

        if (isset($this->changes['visibility'])) {
            $to = (string) $this->changes['visibility']['to'];
            $parts[] = 'the audience is now '.(self::VISIBILITY_LABELS[$to] ?? ucfirst($to));
        }

        return $parts === [] ? 'its settings were changed' : implode(' and ', $parts);
    }

    private function hasReason(): bool
    {
        return $this->reason !== null && trim($this->reason) !== '';
    }
}
