<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Group;
use App\Models\Industry;
use App\Models\Post;
use App\Models\User;
use App\Notifications\Concerns\ChecksBroadcastConfig;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

class NewPostCreatedNotification extends Notification implements ShouldQueue
{
    use ChecksBroadcastConfig, Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public User $sender,
        public Post $post,
        public ?Industry $industry = null,
        public ?Group $group = null,
    ) {}

    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if ($this->hasValidBroadcastConfig()) {
            $channels[] = 'broadcast';
        }

        return $channels;
    }

    protected function notificationData(object $notifiable): array
    {
        $unreadCount = method_exists($notifiable, 'unreadNotifications')
            ? $notifiable->unreadNotifications()->count()
            : 0;

        $isIndustryPost = $this->industry instanceof Industry;
        $senderName = $isIndustryPost
            ? ($this->industry->name ?: trim(($this->sender->first_name ?? '').' '.($this->sender->last_name ?? '')))
            : trim(($this->sender->first_name ?? '').' '.($this->sender->last_name ?? ''));

        $avatarUrl = $isIndustryPost
            ? ($this->industry->logo ?? $this->sender->profile_image_url)
            : $this->sender->profile_image_url;

        $message = $this->group instanceof Group
            ? 'posted in '.$this->group->name
            : 'published a new post';

        return [
            'sender_id' => $this->sender->id,
            'sender_username' => $this->sender->username,
            'sender_name' => $senderName,
            'sender_profile_image_url' => $avatarUrl,
            'industry_id' => $this->industry?->id,
            'industry_name' => $this->industry?->name,
            'industry_slug' => $this->industry?->slug,
            'group_id' => $this->group?->id,
            'post_id' => $this->post->id,
            'visibility' => $this->post->visibility,
            'action_url' => '/mu/post/'.$this->post->id,
            'type' => class_basename(self::class),
            'message' => $message,
            'unread_count' => $unreadCount + 1,
        ];
    }

    public function toDatabase(object $notifiable): array
    {
        return $this->notificationData($notifiable);
    }

    public function toArray(object $notifiable): array
    {
        return $this->notificationData($notifiable);
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage(
            $this->notificationData($notifiable)
        );
    }
}
