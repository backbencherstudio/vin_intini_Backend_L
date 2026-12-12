<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Security notice to the address an account is moving away from: once when the
 * change is started and once when it is done, so a takeover never goes unseen.
 */
class EmailChangeNoticeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const STARTED = 'started';

    public const COMPLETED = 'completed';

    public function __construct(public string $stage, public string $firstName, public string $newEmail)
    {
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
        $masked = self::mask($this->newEmail);
        $completed = $this->stage === self::COMPLETED;

        return (new MailMessage)
            ->subject($completed ? 'Your Mind Unite email was changed' : 'An email change was started on your Mind Unite account')
            ->view('emails.account_security', [
                'heading' => $completed ? 'Your email was changed' : 'Email change started',
                'name' => $this->firstName,
                'lines' => [
                    $completed
                        ? "Your Mind Unite account now uses {$masked}. This address will no longer receive account emails."
                        : "Our support team started moving your Mind Unite account to {$masked}. It changes only if that address confirms.",
                ],
                'info' => 'If you did not ask for this, reply to this email or contact Mind Unite support right away.',
                'actionText' => null,
                'actionUrl' => null,
                'footnote' => null,
            ]);
    }

    /** j***@example.com: enough to recognise, not enough to harvest. */
    public static function mask(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).'***@'.$domain;
    }
}
