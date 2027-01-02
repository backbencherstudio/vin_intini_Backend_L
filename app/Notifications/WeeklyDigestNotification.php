<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\SendsMemberAlertEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The Monday email: new jobs, publications and programs of the last 7 days, one section
 * for each of those the member has on and that has something new for them. One email a
 * week instead of three keeps members' inboxes and our sending volume down.
 */
class WeeklyDigestNotification extends Notification implements ShouldQueue
{
    use Queueable, SendsMemberAlertEmail;

    /**
     * @param  list<array{category: string, noun: string, title: string, items: list<array{title: string, meta?: ?string, url: string}>, total: int, linkLabel: string, linkUrl: string}>  $sections
     */
    public function __construct(public array $sections) {}

    protected function alertCategory(): string
    {
        return 'weekly_digest';
    }

    public function toMail(object $notifiable): MailMessage
    {
        $parts = array_map(
            fn (array $section): string => $section['total'].' new '.$section['noun'].($section['total'] === 1 ? '' : 's'),
            $this->sections,
        );
        $summary = count($parts) > 1
            ? implode(', ', array_slice($parts, 0, -1)).' and '.end($parts)
            : ($parts[0] ?? '');

        return $this->alertMail($notifiable, [
            'subject' => "Your week on Mind Unite: {$summary}",
            'heading' => 'Your week on Mind Unite',
            'intro' => "Here is what was added for you in the last 7 days: {$summary}.",
            'sections' => array_map(function (array $section): array {
                $more = $section['total'] - count($section['items']);

                return [
                    'category' => $section['category'],
                    'title' => $section['title'],
                    'items' => $section['items'],
                    'more' => $more > 0 ? "And {$more} more." : null,
                    'linkLabel' => $section['linkLabel'],
                    'linkUrl' => $section['linkUrl'],
                ];
            }, $this->sections),
        ]);
    }
}
