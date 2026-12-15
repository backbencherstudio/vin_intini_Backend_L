<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A password reset link an admin sent at the member's request. The member sets
 * the new password themselves; the admin never sees or chooses it.
 */
class AdminPasswordResetNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $resetUrl, public int $validMinutes)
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
        $hasPassword = (bool) ($notifiable->has_password ?? true);

        return (new MailMessage)
            ->subject($hasPassword ? 'Reset your Mind Unite password' : 'Set a password for your Mind Unite account')
            ->view('emails.account_security', [
                'heading' => $hasPassword ? 'Reset your password' : 'Set a password',
                'name' => trim((string) ($notifiable->first_name ?? '')),
                'lines' => [
                    $hasPassword
                        ? 'Our support team sent you this link so you can choose a new password for your Mind Unite account.'
                        : 'Our support team sent you this link so you can add a password to your Mind Unite account. You can keep signing in with Google too.',
                ],
                'info' => "The link works once and expires in {$this->validMinutes} minutes. Your current password keeps working until you choose a new one, and choosing one signs you out of every device.",
                'actionText' => $hasPassword ? 'Choose a New Password' : 'Set a Password',
                'actionUrl' => $this->resetUrl,
                'footnote' => 'If you did not ask for this, you can ignore this email; nothing changes on your account. Our team will never ask you for your password.',
            ]);
    }
}
