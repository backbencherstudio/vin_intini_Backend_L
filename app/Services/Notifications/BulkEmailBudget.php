<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use Illuminate\Support\Facades\Cache;

/**
 * A daily ceiling on bulk email (the weekly digest and offer emails). Mail goes through a
 * Gmail account, which stops sending altogether for up to a day once it passes its daily
 * limit; this ceiling keeps bulk mail well under it, so sign-up codes, password resets and
 * login alerts always get through. Set MEMBER_EMAIL_DAILY_LIMIT to change it.
 */
class BulkEmailBudget
{
    public function limit(): int
    {
        return max(0, (int) config('notifications.bulk_daily_limit', 250));
    }

    /**
     * Reserve one email from today's budget; false when today's budget is spent.
     */
    public function take(): bool
    {
        $key = 'bulk-email:sent:'.now()->toDateString();

        Cache::add($key, 0, now()->addDays(2));

        if ((int) Cache::increment($key) <= $this->limit()) {
            return true;
        }

        Cache::decrement($key);

        return false;
    }

    public function remainingToday(): int
    {
        return max(0, $this->limit() - (int) Cache::get('bulk-email:sent:'.now()->toDateString(), 0));
    }
}
