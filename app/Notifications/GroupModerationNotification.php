<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\SendsInAppNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Tell a group's creator that Trust & Safety suspended or restored it.
 */
class GroupModerationNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use SendsInAppNotification;

    public function __construct(
        public int $groupId,
        public string $groupName,
        public ?string $groupSlug,
        public bool $suspended,
        public ?string $reason = null,
    ) {
        $this->afterCommit();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $reason = $this->cleanReason();

        return [
            ...$this->baseNotificationData($notifiable),
            'group_id' => $this->groupId,
            'group_name' => $this->groupName,
            'moderation_action' => $this->suspended ? 'suspended' : 'restored',
            'reason' => $reason,
            'action_url' => '/mu/my-network/group/'.($this->groupSlug ?: $this->groupId),
            'message' => $this->suspended
                ? "has suspended your group \"{$this->groupName}\" because it goes against our Community Guidelines. It is hidden from members until it is restored."
                : "has restored your group \"{$this->groupName}\". It is visible to members again.",
            'description' => $this->suspended && $reason !== null ? "Reason: {$reason}" : null,
        ];
    }

    protected function pushTitle(): string
    {
        return $this->suspended ? 'Your group was suspended' : 'Your group was restored';
    }

    protected function pushBody(): string
    {
        $reason = $this->cleanReason();

        return $this->suspended
            ? "\"{$this->groupName}\" is hidden from members.".($reason !== null ? " Reason: {$reason}" : '')
            : "\"{$this->groupName}\" is visible to members again.";
    }

    private function cleanReason(): ?string
    {
        $reason = trim((string) $this->reason);

        return $reason !== '' ? $reason : null;
    }
}
