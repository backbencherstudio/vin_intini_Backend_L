<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\User;
use App\Notifications\Concerns\ChecksBroadcastConfig;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;
use NotificationChannels\Fcm\FcmChannel;
use NotificationChannels\Fcm\FcmMessage;
use NotificationChannels\Fcm\Resources\Notification as FcmNotification;

/**
 * "X viewed your profile" for a member whose plan shows viewers, or an anonymous
 * "Someone viewed your profile" teaser. An anonymous alert never carries the viewer's
 * id, username or photo, so it cannot be traced back to them.
 */
class ProfileViewedNotification extends Notification implements ShouldQueue
{
    use ChecksBroadcastConfig, Queueable;

    /**
     * @param  array<string, mixed>  $sender
     */
    private function __construct(
        public int $ownerId,
        public array $sender,
        public string $message,
    ) {}

    public static function named(User $owner, User $viewer): self
    {
        return new self($owner->id, [
            'sender_id' => $viewer->id,
            'sender_username' => $viewer->username,
            'sender_name' => trim(($viewer->first_name ?? '').' '.($viewer->last_name ?? '')),
            'sender_profile_image_url' => $viewer->profile_image_url,
            'push_image' => (string) $viewer->notificationImageUrl(),
            'is_anonymous' => false,
        ], 'viewed your profile');
    }

    public static function anonymous(User $owner, ?string $headline = null): self
    {
        return new self($owner->id, [
            'sender_id' => null,
            'sender_username' => null,
            'sender_name' => 'Someone',
            'sender_profile_image_url' => null,
            'push_image' => '',
            'is_anonymous' => true,
        ], filled($headline)
            ? "viewed your profile ({$headline})"
            : 'viewed your profile');
    }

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
            'sender_id' => $this->sender['sender_id'],
            'sender_username' => $this->sender['sender_username'],
            'sender_name' => $this->sender['sender_name'],
            'sender_profile_image_url' => $this->sender['sender_profile_image_url'],
            'is_anonymous' => $this->sender['is_anonymous'],
            'message' => $this->message,
            'action_url' => '/mu/profile-viewers',
            'type' => class_basename(self::class),
            'unread_count' => (int) $notifiable->unreadNotifications()->count() + 1,
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('App.Models.User.'.$this->ownerId)];
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        return FcmMessage::create()
            ->notification(
                FcmNotification::create()
                    ->title($this->sender['sender_name'])
                    ->body($this->message)
            )
            ->data([
                'type' => class_basename(self::class),
                'action_url' => '/mu/profile-viewers',
                'sender_image' => (string) $this->sender['push_image'],
            ]);
    }
}
