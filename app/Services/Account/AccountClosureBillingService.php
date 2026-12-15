<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\StripeService;
use Illuminate\Support\Facades\Log;

/**
 * Stops subscription billing when a member closes their account. A paid-up plan runs to the end
 * of the period already paid for and does not renew. A plan whose renewal is unpaid ends now,
 * with its open invoice voided: otherwise Stripe would keep retrying the card after the account
 * is gone.
 */
class AccountClosureBillingService
{
    public function __construct(private readonly StripeService $stripe) {}

    /** A renewal that failed: Stripe keeps retrying its open invoice, even once set to cancel. */
    public const UNPAID_STATUSES = ['past_due', 'unpaid'];

    /**
     * @return int Subscriptions stopped: ended now (unpaid) or set to end at their period end.
     */
    public function stopRenewals(User $user): int
    {
        $stopped = 0;

        Subscription::query()
            ->where('user_id', $user->id)
            ->where('platform', 'stripe')
            ->whereIn('status', self::UNPAID_STATUSES)
            ->whereNotNull('provider_subscription_id')
            ->each(function (Subscription $subscription) use (&$stopped): void {
                try {
                    $this->stripe->endUnpaidSubscription($subscription->provider_subscription_id);
                    $subscription->update([
                        'status' => 'canceled',
                        'cancel_at_period_end' => false,
                        'canceled_at' => now(),
                        'ends_at' => now(),
                    ]);
                    $stopped++;
                } catch (\Throwable $e) {
                    // The purge job retries before anything is removed.
                    Log::error('Could not end an unpaid subscription on account closure', [
                        'subscription_id' => $subscription->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });

        Subscription::query()
            ->where('user_id', $user->id)
            ->where('platform', 'stripe')
            ->whereIn('status', ['active', 'trialing'])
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
