<?php

namespace App\Notifications;

use App\Notifications\Concerns\ChecksBroadcastConfig;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

class CommentRepliedNotification extends Notification implements ShouldQueue
{
    use ChecksBroadcastConfig, Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(protected $sender, protected $post, protected $comment) {}

    public function via($notifiable): array
    {
        $channels = ['database'];

        if ($this->hasValidBroadcastConfig()) {
            $channels[] = 'broadcast';
        }

        return $channels;
    }

    private function notificationData($notifiable): array
    {
        $unreadCount = $notifiable
            ->unreadNotifications()
            ->count();

        $replyId = $this->comment->id;
        $parentCommentId = $this->comment->comment_id ?? null;

        return [
            'sender_id' => $this->sender->id,
            'sender_username' => $this->sender->username,
            'sender_name' => trim(
                ($this->sender->first_name ?? '').' '.
                ($this->sender->last_name ?? '')
            ),
            'sender_profile_image_url' => $this->sender->profile_image_url,
            'post_id' => $this->post->id,
            'comment_id' => $parentCommentId,
            'reply_id' => $replyId,
            'action_url' => '/mu/post/'.$this->post->id.'?comment_id='.$parentCommentId.'&reply_id='.$replyId,
            'message' => 'replied to your comment',
            'type' => class_basename(self::class),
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
