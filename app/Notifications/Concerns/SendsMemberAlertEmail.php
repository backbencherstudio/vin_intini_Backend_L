<?php

declare(strict_types=1);

namespace App\Notifications\Concerns;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mime\Email;

/**
 * Emails a member opted into (the weekly digest, offers). Each carries a one-click
 * unsubscribe link in the footer and in the List-Unsubscribe headers (RFC 8058), which
 * Gmail and Yahoo require of bulk senders.
 */
trait SendsMemberAlertEmail
{
    /**
     * The category in config/notifications.php the footer's unsubscribe link turns off.
     */
    abstract protected function alertCategory(): string;

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * @param  array{subject: string, heading: string, intro: string, sections?: list<array{category: string, title: string, items: list<array{title: string, meta?: ?string, url: string}>, more?: ?string, linkLabel: string, linkUrl: string}>, buttonLabel?: ?string, buttonUrl?: ?string}  $content
     */
    protected function alertMail(object $notifiable, array $content): MailMessage
    {
        $unsubscribeUrl = $this->unsubscribeUrl($notifiable, $this->alertCategory());

        $sections = array_map(fn (array $section): array => $section + [
            'unsubscribeUrl' => $this->unsubscribeUrl($notifiable, $section['category']),
            'more' => null,
        ], $content['sections'] ?? []);

        return (new MailMessage)
            ->subject($content['subject'])
            ->view('emails.member_alert', [
                'heading' => $content['heading'],
                'intro' => $content['intro'],
                'sections' => $sections,
                'buttonLabel' => $content['buttonLabel'] ?? null,
                'buttonUrl' => $content['buttonUrl'] ?? null,
                'name' => trim((string) ($notifiable->first_name ?? '')) ?: 'there',
                'topic' => config('notifications.categories.'.$this->alertCategory().'.label'),
                'unsubscribeUrl' => $unsubscribeUrl,
                'settingsUrl' => $this->frontendLink('/mu/settings/notifications'),
            ])
            ->withSymfonyMessage(function (Email $message) use ($unsubscribeUrl): void {
                $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$unsubscribeUrl.'>');
                $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            });
    }

    /**
     * A signed link that turns this category's email off. An admin's test send goes to a
     * plain address, which has no settings to change, so it links to the settings page.
     */
    protected function unsubscribeUrl(object $notifiable, string $category): string
    {
        if (! $notifiable instanceof User) {
            return $this->frontendLink('/mu/settings/notifications');
        }

        return url(URL::signedRoute(
            'notifications.unsubscribe',
            ['user' => $notifiable->getKey(), 'category' => $category],
            absolute: false,
        ));
    }

    protected function frontendLink(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$path;
    }
}
