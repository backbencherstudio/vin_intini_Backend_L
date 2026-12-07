<?php

namespace App\Notifications;

use App\Models\Message;
use App\Models\User;
use App\Notifications\Concerns\ChecksBroadcastConfig;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use NotificationChannels\Fcm\FcmChannel;
use NotificationChannels\Fcm\FcmMessage;
use NotificationChannels\Fcm\Resources\Notification as FcmNotification;

class NewMessageNotification extends Notification implements ShouldQueue
{
    use ChecksBroadcastConfig, Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Message $message) {}

    public function via(User $notifiable): array
    {
        return $this->canSendFcm($notifiable)
            ? [FcmChannel::class]
            : [];
    }

    public function toFcm($notifiable): FcmMessage
    {
        $sender = $this->message->sender()->withTrashed()->first();
        $senderImage = $sender?->notificationImageUrl() ?? '';

        $body = $this->message->type === 'text'
            ? (string) ($this->message->message ?? '')
            : 'Sent a '.$this->message->type;

        $senderName = trim(($sender?->first_name ?? '').' '.($sender?->last_name ?? ''));
        $firstName = (string) ($sender?->first_name ?? '');

        return FcmMessage::create()
            ->notification(
                FcmNotification::create()
                    ->title($firstName)
                    ->body($body)
            )
            ->android(['notification' => ['sound' => 'default']])
            ->ios(['payload' => ['aps' => ['sound' => 'default']]])
            ->data([
                'title' => $firstName,
                'body' => (string) $body,
                'conversation_id' => (string) $this->message->conversation_id,
                'message_id' => (string) $this->message->id,
                'sender_id' => (string) ($sender?->id ?? $this->message->sender_id ?? ''),
                'sender_name' => $senderName,
                'sender_image' => (string) $senderImage,
                'has_premium' => $sender?->hasVerifiedBadge() ? '1' : '0',
                'type' => (string) $this->message->type,
            ]);
    }
}
