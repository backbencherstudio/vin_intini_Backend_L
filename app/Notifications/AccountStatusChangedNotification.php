<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Email a member when their account is suspended or reactivated. Sent by
 * email because a suspended member can no longer open the app.
 */
class AccountStatusChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public bool $suspended,
        public ?string $reason = null,
    ) {
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $reason = trim((string) $this->reason);
        $name = trim((string) ($notifiable->first_name ?? '')) ?: 'there';

        if (! $this->suspended) {
            return (new MailMessage)
                ->subject('Your Mind Unite account has been reactivated')
                ->greeting("Hi {$name},")
                ->line('Your Mind Unite account has been reactivated. You can sign in again.')
                ->action('Sign in', rtrim((string) config('app.frontend_url'), '/').'/login');
        }

        $mail = (new MailMessage)
            ->subject('Your Mind Unite account has been suspended')
            ->greeting("Hi {$name},")
            ->line('Your Mind Unite account has been suspended because it goes against our Community Guidelines.');

        if ($reason !== '') {
            $mail->line("Reason: {$reason}");
        }

        return $mail->line('If you believe this is a mistake, reply to this email or contact our support team to request a review.');
    }
}
