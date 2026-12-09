<?php

declare(strict_types=1);

namespace App\Notifications\Concerns;

use Illuminate\Notifications\Messages\BroadcastMessage;
use NotificationChannels\Fcm\FcmChannel;
use NotificationChannels\Fcm\FcmMessage;
use NotificationChannels\Fcm\Resources\Notification as FcmNotification;

/**
 * Standard in-app delivery for Trust & Safety notifications: stored in the
 * notification center, pushed live when broadcasting is configured, and sent
 * to the member's devices when they have push enabled.
 *
 * Classes provide toArray(), pushTitle() and pushBody().
 */
trait SendsInAppNotification
{
    use ChecksBroadcastConfig;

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

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }

    public function toFcm(object $notifiable): FcmMessage
    {
        return FcmMessage::create()
            ->notification(FcmNotification::create()->title($this->pushTitle())->body($this->pushBody()))
            ->data(['type' => class_basename(static::class)]);
    }

    /**
     * Fields every notification row carries for the member notification center.
     *
     * @return array<string, mixed>
     */
    protected function baseNotificationData(object $notifiable): array
    {
        return [
            'sender_name' => 'Mind Unite Team',
            'sender_username' => null,
            'sender_profile_image_url' => null,
            'type' => class_basename(static::class),
            'unread_count' => method_exists($notifiable, 'unreadNotifications')
                ? (int) $notifiable->unreadNotifications()->count() + 1
                : 1,
        ];
    }

    abstract protected function pushTitle(): string;

    abstract protected function pushBody(): string;
}
