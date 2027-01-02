<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\MemberEmail;
use App\Models\User;
use App\Services\Notifications\BulkEmailBudget;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Sends an admin's email to every member who agreed to "Premium features and offers",
 * within the daily bulk email limit. Each member it reaches is recorded; when today's
 * limit runs out it queues itself for tomorrow and carries on with the rest.
 */
class SendOfferAnnouncement implements ShouldQueue
{
    use Queueable;

    public function __construct(public MemberEmail $memberEmail) {}

    public function handle(BulkEmailBudget $budget): void
    {
        if ($this->memberEmail->status !== MemberEmail::STATUS_SENDING) {
            return;
        }

        $notification = $this->memberEmail->toNotification();
        $cutShort = false;

        $this->remainingAudience()->chunkById(200, function (Collection $members) use ($budget, $notification, &$cutShort): bool {
            foreach ($members as $member) {
                if (! $budget->take()) {
                    $cutShort = true;

                    return false;
                }

                $member->notify($notification);
                $this->memberEmail->recipients()->create(['user_id' => $member->id, 'sent_at' => now()]);
                $this->memberEmail->increment('sent_count');
            }

            return true;
        }, 'users.id', 'id');

        if ($cutShort) {
            $nextBatchAt = now()->addDay()->startOfDay()->addHours(14);
            $this->memberEmail->update([
                'recipient_count' => $this->memberEmail->sent_count + $this->remainingAudience()->count(),
                'next_batch_at' => $nextBatchAt,
            ]);
            self::dispatch($this->memberEmail)->delay($nextBatchAt);

            return;
        }

        $this->memberEmail->update([
            'status' => MemberEmail::STATUS_SENT,
            'recipient_count' => $this->memberEmail->sent_count,
            'next_batch_at' => null,
            'finished_at' => now(),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        $this->memberEmail->update(['status' => MemberEmail::STATUS_FAILED, 'next_batch_at' => null]);
    }

    /**
     * @return Builder<User>
     */
    private function remainingAudience(): Builder
    {
        return self::audience()->whereDoesntHave(
            'memberEmailsReceived',
            fn (Builder $received) => $received->where('member_email_id', $this->memberEmail->id),
        );
    }

    /**
     * Members who agreed to offer emails and can receive them.
     *
     * @return Builder<User>
     */
    public static function audience(): Builder
    {
        return User::query()
            ->visibleToMembers()
            ->excludeAdmins()
            ->where('is_verified', true)
            ->whereHas('profile', fn (Builder $profile) => $profile->where('notify_offers', true));
    }
}
