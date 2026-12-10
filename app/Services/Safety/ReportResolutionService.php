<?php

declare(strict_types=1);

namespace App\Services\Safety;

use App\Models\User;
use App\Models\UserReport;
use App\Notifications\ReportOutcomeNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Closes reports and tells each reporter the outcome. Every path that
 * settles a report (report queue, post moderation, related reports) goes
 * through here so no reporter is left without an answer.
 */
class ReportResolutionService
{
    /**
     * Close every still-open report matched by the query.
     *
     * @param  Builder<UserReport>  $query
     * @return int Number of reports closed.
     */
    public function close(Builder $query, string $status, ?string $action, ?User $admin, ?string $note = null): int
    {
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;

        // Lock the rows so two moderators closing the same reports at once
        // cannot both announce the outcome to the reporter.
        $reports = DB::transaction(function () use ($query, $status, $action, $admin, $note) {
            $reports = (clone $query)->whereIn('status', UserReport::OPEN_STATUSES)->lockForUpdate()->get();

            if ($reports->isEmpty()) {
                return $reports;
            }

            UserReport::whereKey($reports->modelKeys())->update([
                'status' => $status,
                'moderation_action' => $action,
                'reviewed_by' => $admin?->id,
                'reviewed_at' => now(),
                'updated_at' => now(),
            ]);

            if ($note !== null) {
                UserReport::whereKey($reports->modelKeys())->whereNull('admin_note')->update(['admin_note' => $note]);
            }

            return $reports;
        });

        foreach ($reports as $report) {
            $report->forceFill(['status' => $status, 'moderation_action' => $action]);
            $this->notifyReporter($report);
        }

        return $reports->count();
    }

    /**
     * Tell the member who filed a now-closed report what happened.
     */
    public function notifyReporter(UserReport $report): void
    {
        if ($report->isOpen() || ! $report->reporter_id) {
            return;
        }

        $reporter = User::find($report->reporter_id);
        if (! $reporter instanceof User) {
            return;
        }

        try {
            $reporter->notify(ReportOutcomeNotification::forReport($report));
        } catch (\Throwable $e) {
            Log::warning('Failed to notify reporter about report outcome.', [
                'report_id' => $report->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
