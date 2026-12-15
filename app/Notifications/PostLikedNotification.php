<?php

namespace App\Notifications;

use App\Notifications\Concerns\ChecksBroadcastConfig;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

class PostLikedNotification extends Notification implements ShouldQueue
{
    use ChecksBroadcastConfig, Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(protected $sender, protected $post) {}

    public function via($notifiable): array
    {
        $channels = ['database'];

        if ($this->hasValidBroadcastConfig()) {
            $channels[] = 'broadcast';
        }

        return $channels;
    }

    protected function notificationData($notifiable): array
    {
        $unreadCount = $notifiable
            ->unreadNotifications()
            ->count();

        return [
            'sender_id' => $this->sender->id,
            'sender_username' => $this->sender->username,
            'sender_name' => $this->sender->first_name.' '.$this->sender->last_name,
            'sender_profile_image_url' => $this->sender->profile_image_url,
            'post_id' => $this->post->id,
            'action_url' => '/mu/post/'.$this->post->id,
            'type' => class_basename(self::class),
            'message' => 'liked your post',
            'unread_count' => $unreadCount + 1,
        ];
    }

    public function toDatabase($notifiable): array
    {
        return $this->notificationData($notifiable);
    }

    public function toBroadcast($notifiable): BroadcastMessage
    {
        return new BroadcastMessage(
            $this->notificationData($notifiable)
        );
    }
}
