<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\UserReport;
use App\Notifications\Concerns\SendsInAppNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Close the loop with the member who filed a report: tell them it was
 * reviewed and whether action was taken. Moderator notes and the exact
 * sanction stay private to protect the reported member.
 */
class ReportOutcomeNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use SendsInAppNotification;

    public const OUTCOME_ACTION_TAKEN = 'action_taken';

    /** The issue was confirmed but needed no takedown (e.g. already handled). */
    public const OUTCOME_RESOLVED = 'resolved';

    public const OUTCOME_NO_VIOLATION = 'no_violation';

    public function __construct(
        public int $reportId,
        public string $targetType,
        public string $outcome,
    ) {
        $this->afterCommit();
    }

    public static function forReport(UserReport $report): self
    {
        return new self(
            (int) $report->id,
            (string) ($report->reportable_type ?: UserReport::TYPE_USER),
            self::outcomeOf($report),
        );
    }

    /**
     * What the reporter is told about a closed report; null while it is open.
     */
    public static function outcomeOf(UserReport $report): ?string
    {
        if ($report->isOpen()) {
            return null;
        }

        if ($report->status === UserReport::STATUS_DISMISSED) {
            return self::OUTCOME_NO_VIOLATION;
        }

        return $report->moderation_action !== null && $report->moderation_action !== UserReport::ACTION_NONE
            ? self::OUTCOME_ACTION_TAKEN
            : self::OUTCOME_RESOLVED;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            ...$this->baseNotificationData($notifiable),
            'report_id' => $this->reportId,
            'report_outcome' => $this->outcome,
            'content_type' => $this->targetType,
            'action_url' => '/mu/my-reports',
            'message' => match ($this->outcome) {
                self::OUTCOME_ACTION_TAKEN => "reviewed your report about a {$this->label()} and took action. Thank you for helping keep Mind Unite safe.",
                self::OUTCOME_RESOLVED => "reviewed your report about a {$this->label()}. We confirmed the issue and it has been addressed. Thank you for reporting it.",
                default => "reviewed your report about a {$this->label()}. It doesn't go against our Community Guidelines, so no action was taken.",
            },
            'description' => null,
        ];
    }

    protected function pushTitle(): string
    {
        return 'Update on your report';
    }

    protected function pushBody(): string
    {
        return match ($this->outcome) {
            self::OUTCOME_ACTION_TAKEN => "We took action on the {$this->label()} you reported.",
            self::OUTCOME_RESOLVED => "We confirmed the issue with the {$this->label()} you reported.",
            default => "We reviewed the {$this->label()} you reported and found no violation.",
        };
    }

    private function label(): string
    {
        return strtolower(UserReport::REPORTABLE_LABELS[$this->targetType] ?? 'item');
    }
}
