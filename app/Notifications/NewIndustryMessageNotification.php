<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\IndustryMessage;
use App\Models\User;
use App\Notifications\Concerns\ChecksBroadcastConfig;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use NotificationChannels\Fcm\FcmChannel;
use NotificationChannels\Fcm\FcmMessage;
use NotificationChannels\Fcm\Resources\Notification as FcmNotification;

class NewIndustryMessageNotification extends Notification implements ShouldQueue
{
    use ChecksBroadcastConfig, Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public IndustryMessage $message) {}

    public function via(User $notifiable): array
    {
        return $this->canSendFcm($notifiable)
            ? [FcmChannel::class]
            : [];
    }

    public function toFcm($notifiable): FcmMessage
    {
        $this->message->loadMissing(['conversation.industry', 'sender']);
        $sender = $this->message->sender;
        $industry = $this->message->conversation?->industry;

        $isIndustrySender = $this->message->sender_type === 'industry';
        $title = $isIndustrySender
            ? ($industry?->name ?? 'Company')
            : trim(($sender?->first_name ?? '').' '.($sender?->last_name ?? ''));
        $senderImage = $isIndustrySender
            ? ($industry?->logo ?? '')
            : ($sender?->notificationImageUrl() ?? '');

        $body = $this->message->type === 'text'
            ? (string) $this->message->message
            : 'Sent a '.$this->message->type;

        return FcmMessage::create()
            ->notification(
                FcmNotification::create()
                    ->title($title)
                    ->body($body)
            )
            ->android(['notification' => ['sound' => 'default']])
            ->ios(['payload' => ['aps' => ['sound' => 'default']]])
            ->data([
                'title' => (string) $title,
                'body' => (string) $body,
                'conversation_id' => (string) $this->message->industry_conversation_id,
                'industry_id' => (string) ($industry?->id ?? ''),
                'message_id' => (string) $this->message->id,
                'sender_type' => (string) $this->message->sender_type,
                'sender_id' => (string) $this->message->sender_id,
                'sender_name' => (string) $title,
                'sender_image' => (string) $senderImage,
                'type' => (string) $this->message->type,
                'channel_scope' => 'industry',
            ]);
    }
}
