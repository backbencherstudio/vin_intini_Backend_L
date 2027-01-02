<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\SendsMemberAlertEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A membership news or promotion email an admin sends to members who agreed to offers.
 */
class OfferAnnouncementNotification extends Notification implements ShouldQueue
{
    use Queueable, SendsMemberAlertEmail;

    public function __construct(
        public string $subject,
        public string $heading,
        public string $message,
        public ?string $buttonLabel = null,
        public ?string $buttonUrl = null,
    ) {}

    protected function alertCategory(): string
    {
        return 'offers';
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->alertMail($notifiable, [
            'subject' => $this->subject,
            'heading' => $this->heading,
            'intro' => $this->message,
            'buttonLabel' => $this->buttonUrl ? ($this->buttonLabel ?: 'Learn more') : null,
            'buttonUrl' => $this->buttonUrl,
        ]);
    }
}
