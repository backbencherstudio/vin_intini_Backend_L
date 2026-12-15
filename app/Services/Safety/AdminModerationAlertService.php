<?php

declare(strict_types=1);

namespace App\Services\Safety;

use App\Models\ModerationAppeal;
use App\Models\User;
use App\Models\UserReport;
use App\Notifications\AdminModerationAlertNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Alerts every administrator when Trust & Safety work arrives.
 *
 * To keep the bell useful during a pile-on, only the first open report on an
 * item raises an alert. A later report raises one again only when it is the
 * first high-priority report (harassment, hate speech, scam) on that item.
 */
class AdminModerationAlertService
{
    public function reportSubmitted(UserReport $report): void
    {
        $type = $report->reportable_type ?: UserReport::TYPE_USER;
        $label = UserReport::REPORTABLE_LABELS[$type] ?? ucfirst($type);
        $reasonLabel = UserReport::REASON_LABELS[$report->reason] ?? ucfirst((string) $report->reason);
        $isHighPriority = $report->isHighPriority();

        $otherOpenReports = UserReport::query()
            ->where('reportable_type', $type)
            ->where('reportable_id', $report->reportable_id)
            ->whereIn('status', UserReport::OPEN_STATUSES)
            ->whereKeyNot($report->id);

        if ((clone $otherOpenReports)->exists()) {
            $alreadyHighPriority = (clone $otherOpenReports)
                ->whereIn('reason', UserReport::HIGH_PRIORITY_REASONS)
                ->exists();

            if (! $isHighPriority || $alreadyHighPriority) {
                return;
            }
        }

        $openOnItem = (clone $otherOpenReports)->count() + 1;

        $this->send(new AdminModerationAlertNotification(
            kind: AdminModerationAlertNotification::KIND_REPORT,
            title: "New report: {$label}",
            body: $openOnItem > 1
                ? "A {$label} was reported for {$reasonLabel}. It now has {$openOnItem} open reports."
                : "A {$label} was reported for {$reasonLabel}.",
            actionUrl: '/dashboard/safety-reports?report='.$report->id,
            isHighPriority: $isHighPriority,
            details: [
                'report_id' => (int) $report->id,
                'reportable_type' => $type,
                'reportable_label' => $label,
                'reason' => $report->reason,
                'reason_label' => $reasonLabel,
                'open_reports_on_item' => $openOnItem,
            ],
        ), excludeUserId: (int) $report->reporter_id);
    }

    public function appealSubmitted(ModerationAppeal $appeal): void
    {
        $this->send(new AdminModerationAlertNotification(
            kind: AdminModerationAlertNotification::KIND_APPEAL,
            title: 'New appeal',
            body: 'A member is appealing a hidden post and asks for it to be reviewed again.',
            actionUrl: '/dashboard/safety-reports?tab=appeals',
            details: [
                'appeal_id' => (int) $appeal->id,
                'post_id' => (int) $appeal->appealable_id,
            ],
        ), excludeUserId: (int) $appeal->user_id);
    }

    private function send(AdminModerationAlertNotification $notification, int $excludeUserId): void
    {
        try {
            $admins = $this->administrators($excludeUserId);
            if ($admins->isNotEmpty()) {
                Notification::send($admins, $notification);
            }
        } catch (\Throwable $e) {
            // An alert outage must never lose the member's report or appeal.
            Log::warning('Failed to alert administrators about moderation work.', [
                'kind' => $notification->kind,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return Collection<int, User>
     */
    private function administrators(int $excludeUserId): Collection
    {
        return User::query()
            ->whereHas('roles', fn ($q) => $q->where('name', 'admin'))
            ->where('is_suspended', false)
            ->whereKeyNot($excludeUserId)
            ->get();
    }
}
