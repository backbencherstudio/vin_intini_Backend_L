<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent by an admin to a member who signed up but never finished setting up
 * their profile.
 */
class OnboardingReminderNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public bool $emailVerified)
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
        // Same design as the other account emails (resources/views/emails).
        return (new MailMessage)
            ->subject($this->emailVerified
                ? 'Finish setting up your Mind Unite profile'
                : 'Confirm your email to finish signing up for Mind Unite')
            ->view('emails.onboarding_reminder', [
                'name' => trim((string) ($notifiable->first_name ?? '')),
                'emailVerified' => $this->emailVerified,
                'actionUrl' => rtrim((string) config('app.frontend_url'), '/').'/login',
            ]);
    }
}
