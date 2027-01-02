<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\User;
use NotificationChannels\Fcm\FcmChannel;

/**
 * A member's notification settings: which categories (config/notifications.php) reach them
 * on which channel. Only choices that differ from a category's default are stored.
 */
class NotificationPreferences
{
    /** @var list<string> */
    public const CHANNELS = ['in_app', 'push', 'email'];

    /**
     * @return array<string, array{label: string, description: string, audience: string, locked?: bool, hidden?: bool, profile_field?: string, unsubscribes?: list<string>, channels: array<string, bool>, notifications: list<class-string>}>
     */
    public function categories(): array
    {
        return config('notifications.categories', []);
    }

    public function categoryOf(object $notification): ?string
    {
        foreach ($this->categories() as $key => $category) {
            if (in_array($notification::class, $category['notifications'], true)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * The settings channel a Laravel delivery channel belongs to; null for channels the
     * settings do not cover.
     */
    public function settingsChannel(string $deliveryChannel): ?string
    {
        return match ($deliveryChannel) {
            'database', 'broadcast' => 'in_app',
            'mail' => 'email',
            FcmChannel::class, 'fcm' => 'push',
            default => null,
        };
    }

    /**
     * Whether this notification may reach the member on this delivery channel. Notifications
     * outside the categories, locked categories and channels a category does not list are
     * always allowed, so a gap in the settings never silences a notice by accident.
     */
    public function allows(User $member, object $notification, string $deliveryChannel): bool
    {
        $categoryKey = $this->categoryOf($notification);
        $channel = $this->settingsChannel($deliveryChannel);

        if ($categoryKey === null || $channel === null) {
            return true;
        }

        $category = $this->categories()[$categoryKey];

        if (($category['locked'] ?? false) || ! array_key_exists($channel, $category['channels'])) {
            return true;
        }

        if (isset($category['profile_field'])) {
            return $this->profileChoice($member, $category['profile_field']);
        }

        $choice = $member->notificationPreferences()
            ->where('category', $categoryKey)
            ->where('channel', $channel)
            ->value('enabled');

        return $choice === null ? (bool) $category['channels'][$channel] : (bool) $choice;
    }

    /**
     * The categories this member sees in their settings, with each channel's current value.
     * A channel the category does not send on is null.
     *
     * @return list<array{key: string, label: string, description: string, locked: bool, channels: array<string, bool|null>}>
     */
    public function forMember(User $member): array
    {
        $choices = $member->notificationPreferences()
            ->get(['category', 'channel', 'enabled'])
            ->mapWithKeys(fn ($row): array => [$row->category.'.'.$row->channel => (bool) $row->enabled]);

        $ownsCompany = $this->ownsCompany($member);
        $rows = [];

        foreach ($this->categories() as $key => $category) {
            if (($category['hidden'] ?? false) || ($category['audience'] === 'industry' && ! $ownsCompany)) {
                continue;
            }

            $locked = (bool) ($category['locked'] ?? false);
            $channels = [];

            foreach (self::CHANNELS as $channel) {
                $channels[$channel] = match (true) {
                    ! array_key_exists($channel, $category['channels']) => null,
                    $locked => true,
                    isset($category['profile_field']) => $this->profileChoice($member, $category['profile_field']),
                    default => $choices[$key.'.'.$channel] ?? (bool) $category['channels'][$channel],
                };
            }

            $rows[] = [
                'key' => $key,
                'label' => $category['label'],
                'description' => $category['description'],
                'locked' => $locked,
                'channels' => $channels,
            ];
        }

        return $rows;
    }

    /**
     * Save the member's choices. A choice equal to the default removes the stored row.
     *
     * @param  list<array{category: string, channel: string, enabled: bool}>  $choices
     */
    public function update(User $member, array $choices): void
    {
        foreach ($choices as $choice) {
            $category = $this->categories()[$choice['category']];
            $enabled = (bool) $choice['enabled'];

            if (isset($category['profile_field'])) {
                $member->profile?->update([$category['profile_field'] => $enabled]);

                continue;
            }

            $default = (bool) $category['channels'][$choice['channel']];
            $match = ['category' => $choice['category'], 'channel' => $choice['channel']];

            if ($enabled === $default) {
                $member->notificationPreferences()->where($match)->delete();

                continue;
            }

            $member->notificationPreferences()->updateOrCreate($match, ['enabled' => $enabled]);
        }
    }

    /**
     * Whether the member may change this category on this channel.
     */
    public function isEditable(string $categoryKey, string $channel): bool
    {
        $category = $this->categories()[$categoryKey] ?? null;

        return $category !== null
            && ! ($category['locked'] ?? false)
            && ! ($category['hidden'] ?? false)
            && array_key_exists($channel, $category['channels']);
    }

    /**
     * Turn one category off for email, from an email's unsubscribe link.
     */
    public function unsubscribeFromEmail(User $member, string $categoryKey): void
    {
        $choices = array_map(
            fn (string $key): array => ['category' => $key, 'channel' => 'email', 'enabled' => false],
            array_values(array_filter(
                $this->unsubscribeTargets($categoryKey),
                fn (string $key): bool => $this->isEditable($key, 'email'),
            )),
        );

        $this->update($member, $choices);
    }

    /**
     * Whether an email of this category can carry an unsubscribe link: an editable email
     * category, or an email (the weekly digest) whose link turns editable categories off.
     */
    public function canUnsubscribe(string $categoryKey): bool
    {
        return collect($this->unsubscribeTargets($categoryKey))
            ->contains(fn (string $key): bool => $this->isEditable($key, 'email'));
    }

    /**
     * @return list<string>
     */
    private function unsubscribeTargets(string $categoryKey): array
    {
        return $this->categories()[$categoryKey]['unsubscribes'] ?? [$categoryKey];
    }

    /**
     * A member without a profile has not agreed to these emails yet.
     */
    private function profileChoice(User $member, string $field): bool
    {
        return (bool) ($member->profile?->{$field} ?? false);
    }

    private function ownsCompany(User $member): bool
    {
        return $member->industry()->exists();
    }
}
