<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\StripeService;
use Illuminate\Support\Facades\Log;

/**
 * Stops subscription renewals when a member closes their account. Access runs
 * to the end of the period already paid for; nothing renews after that.
 */
class AccountClosureBillingService
{
    public function __construct(private readonly StripeService $stripe) {}

    /**
     * @return int Subscriptions set to end at their period end.
     */
    public function stopRenewals(User $user): int
    {
        $stopped = 0;

        Subscription::query()
            ->where('user_id', $user->id)
            ->where('platform', 'stripe')
            ->whereIn('status', ['active', 'trialing', 'past_due'])
            ->where('cancel_at_period_end', false)
            ->whereNotNull('provider_subscription_id')
            ->each(function (Subscription $subscription) use (&$stopped): void {
                try {
                    $this->stripe->cancelSubscription($subscription->provider_subscription_id, true);
                    $subscription->update(['cancel_at_period_end' => true]);
                    $stopped++;
                } catch (\Throwable $e) {
                    // The purge job retries before anything is removed.
                    Log::error('Could not stop subscription renewal on account closure', [
                        'subscription_id' => $subscription->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });

        return $stopped;
    }
}
