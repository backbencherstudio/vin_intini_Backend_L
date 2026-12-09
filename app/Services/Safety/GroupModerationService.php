<?php

declare(strict_types=1);

namespace App\Services\Safety;

use App\Models\Group;
use App\Models\User;
use App\Models\UserReport;
use App\Notifications\GroupModerationNotification;
use App\Services\Security\SecurityAuditService;
use Illuminate\Support\Facades\Log;

/**
 * Single place for suspending and restoring groups, whether from Group
 * Management or a safety report. A suspended group — and every post shared
 * in it — disappears for everyone except its creator; nothing is deleted, so
 * restoring brings it all back.
 */
class GroupModerationService
{
    public function __construct(
        protected SecurityAuditService $auditService,
        protected ReportResolutionService $reportResolution,
    ) {}

    /**
     * @param  array<string, mixed>  $context  Extra audit details (e.g. the report that led to it).
     * @return bool Whether the group state changed.
     */
    public function suspend(Group $group, ?User $admin, ?string $reason, array $context = []): bool
    {
        if ($group->isSuspended()) {
            return false;
        }

        $reason = $this->clean($reason);

        $group->forceFill([
            'suspended_at' => now(),
            'suspension_reason' => $reason,
            'suspended_by' => $admin?->id,
        ])->save();

        // The group is gone, so every open report about it is settled by this decision.
        $closedReports = $this->reportResolution->close(
            UserReport::query()
                ->where('reportable_type', UserReport::TYPE_GROUP)
                ->where('reportable_id', $group->id),
            UserReport::STATUS_RESOLVED,
            UserReport::ACTION_REMOVE_CONTENT,
            $admin,
            $reason,
        );

        $this->auditService->log($admin, 'admin.group.suspended', [
            'group_id' => $group->id,
            'reason' => $reason,
            'reports_closed' => $closedReports,
            ...$context,
        ], 'warning');

        $this->notifyCreator($group, true, $reason);

        return true;
    }

    /**
     * @return bool Whether the group state changed.
     */
    public function restore(Group $group, ?User $admin): bool
    {
        if (! $group->isSuspended()) {
            return false;
        }

        $group->forceFill([
            'suspended_at' => null,
            'suspension_reason' => null,
            'suspended_by' => null,
        ])->save();

        $this->auditService->log($admin, 'admin.group.restored', ['group_id' => $group->id]);

        $this->notifyCreator($group, false, null);

        return true;
    }

    private function notifyCreator(Group $group, bool $suspended, ?string $reason): void
    {
        $creator = User::find($group->creator_id);
        if (! $creator instanceof User) {
            return;
        }

        try {
            $creator->notify(new GroupModerationNotification(
                (int) $group->id,
                (string) $group->name,
                $group->slug,
                $suspended,
                $reason,
            ));
        } catch (\Throwable $e) {
            // A broadcast or push outage must never undo a completed moderation action.
            Log::warning('Failed to notify group creator about moderation.', [
                'group_id' => $group->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function clean(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}
