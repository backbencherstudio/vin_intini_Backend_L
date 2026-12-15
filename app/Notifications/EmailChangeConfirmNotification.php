<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the new address when an admin starts an email change. The change
 * happens only when this link is opened, which proves the member owns it.
 */
class EmailChangeConfirmNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $firstName, public string $confirmUrl, public int $validHours)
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
        return (new MailMessage)
            ->subject('Confirm your new email for Mind Unite')
            ->view('emails.account_security', [
                'heading' => 'Confirm your new email',
                'name' => $this->firstName,
                'lines' => [
                    'Our support team started moving your Mind Unite account to this email address. Confirm it to finish the change.',
                ],
                'info' => "The link expires in {$this->validHours} hours. Once you confirm, you sign in with this address, and you are signed out of every device.",
                'actionText' => 'Confirm New Email',
                'actionUrl' => $this->confirmUrl,
                'footnote' => 'If you do not have a Mind Unite account or did not ask for this, ignore this email; nothing will change.',
            ]);
    }
}
