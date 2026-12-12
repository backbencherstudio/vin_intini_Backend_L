<?php

namespace App\Services\Billing;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\SubscriptionUpdateNotification as Update;
use Illuminate\Support\Carbon;

class RevenueCatWebhookService
{
    public function __construct(private readonly SubscriptionNotifier $notifier) {}

    public function handle(array $payload): void
    {
        $event = $payload['event'] ?? [];
        $type = $event['type'] ?? null;

        // TestFlight and App Review purchases are free sandbox purchases: they must not unlock paid plans in production.
        if (strtoupper((string) ($event['environment'] ?? '')) === 'SANDBOX' && app()->isProduction()) {
            return;
        }

        match ($type) {
            'INITIAL_PURCHASE' => $this->handleInitialPurchase($event, $payload),
            'RENEWAL' => $this->handleRenewal($event, $payload),
            'CANCELLATION' => $this->handleCancellation($event),
            'UNCANCELLATION' => $this->handleUncancellation($event),
            'NON_RENEWING_PURCHASE' => $this->handleNonRenewingPurchase($event, $payload),
            'SUBSCRIPTION_PAUSED' => $this->handleStatusChange($event, 'paused'),
            'SUBSCRIPTION_RESUMED' => $this->handleStatusChange($event, 'active'),
            'PRODUCT_CHANGE' => $this->handleProductChange($event),
            'BILLING_ISSUE' => $this->handleBillingIssue($event),
            'REFUND' => $this->handleRefund($event),
            'SUBSCRIPTION_PERIOD_CHANGED' => $this->handlePeriodChanged($event),
            'EXPIRATION' => $this->handleExpiration($event),
            'TRANSFER' => $this->handleTransfer($event),
            default => null,
        };
    }

    private function handleInitialPurchase(array $event, array $payload): void
    {
        $user = $this->resolveUser($event, $payload);
        if (! $user instanceof User) {
            return;
        }

        $isTrial = ($event['period_type'] ?? null) === 'TRIAL' || ! empty($event['is_trial_period']);
        $subscription = $this->upsertSubscription($event, $user, $isTrial ? 'trialing' : 'active');

        $payment = $this->recordTransaction($event, $subscription, 'succeeded');
        $this->notifier->started($subscription->load('plan', 'user'), $payment);
    }

    private function handleRenewal(array $event, array $payload): void
    {
        $user = $this->resolveUser($event, $payload);
        if (! $user instanceof User) {
            return;
        }

        $subscription = $this->upsertSubscription($event, $user, 'active');

        $payment = $this->recordTransaction($event, $subscription, 'succeeded');
        if ($payment instanceof Transaction) {
            $this->notifier->renewed($subscription->load('plan', 'user'), $payment);
        }
    }

    private function handleCancellation(array $event): void
    {
        $subscription = $this->findSubscription($event);
        if (! $subscription instanceof Subscription) {
            return;
        }

        // CANCELLATION means auto-renew was turned off: the member keeps what they paid for
        // until it expires, and EXPIRATION ends it.
        $subscription->update([
            'cancel_at_period_end' => true,
            'canceled_at' => now(),
            'ends_at' => $this->fromTimestamp($event['expiration_at_ms'] ?? $event['expiration_at'] ?? $event['cancel_at'] ?? null) ?? $subscription->current_period_end,
        ]);

        // A billing error and a refund also arrive as CANCELLATION; BILLING_ISSUE and REFUND tell those.
        if (! in_array($event['cancel_reason'] ?? null, ['BILLING_ERROR', 'CUSTOMER_SUPPORT'], true)) {
            $this->notifier->cancellationScheduled($subscription, Update::BY_STORE);
        }
    }

    private function handleUncancellation(array $event): void
    {
        $subscription = $this->findSubscription($event);
        if (! $subscription instanceof Subscription) {
            return;
        }

        $subscription->update([
            'status' => 'active',
            'cancel_at_period_end' => false,
            'canceled_at' => null,
            'ends_at' => null,
        ]);

        $this->notifier->resumed($subscription, Update::BY_STORE);
    }

    private function handleNonRenewingPurchase(array $event, array $payload): void
    {
        $user = $this->resolveUser($event, $payload);
        if (! $user instanceof User) {
            return;
        }

        $this->upsertSubscription($event, $user, 'active');
    }

    private function handleStatusChange(array $event, string $status): void
    {
        $subscription = $this->findSubscription($event);
        if (! $subscription instanceof Subscription) {
            return;
        }

        $subscription->update(['status' => $status]);
    }

    private function handleBillingIssue(array $event): void
    {
        $subscription = $this->findSubscription($event);
        if (! $subscription instanceof Subscription) {
            return;
        }

        $subscription->update(['status' => 'past_due']);
        $this->notifier->paymentFailed($subscription, (string) ($event['id'] ?? $event['transaction_id'] ?? ''));
    }

    private function handleProductChange(array $event): void
    {
        $subscription = $this->findSubscription($event);
        if (! $subscription instanceof Subscription) {
            return;
        }

        $plan = $this->resolvePlan($event);

        $subscription->update([
            'plan_id' => $plan?->id,
            'product_id' => $event['product_id'] ?? $subscription->product_id,
            'status' => 'active',
        ]);
    }

    private function handleRefund(array $event): void
    {
        $transactionId = $event['transaction_id'] ?? null;

        $transaction = $transactionId ? Transaction::where('provider_transaction_id', $transactionId)->first() : null;
        $transaction?->update([
            'status' => 'refunded',
            'refunded_amount' => $transaction->amount,
            'refunded_at' => now(),
        ]);

        $subscription = $this->findSubscription($event);
        $wasLive = $subscription?->isActive() || in_array($subscription?->status, ['past_due', 'paused'], true);
        $subscription?->update([
            'status' => 'canceled',
            'canceled_at' => now(),
            'ends_at' => now(),
        ]);

        if ($transaction instanceof Transaction && $transaction->subscription_id !== null) {
            $this->notifier->refunded($transaction);
        }
        if ($subscription instanceof Subscription && $wasLive) {
            $this->notifier->ended($subscription, Update::ENDED_REFUNDED);
        }
    }

    private function handlePeriodChanged(array $event): void
    {
        $subscription = $this->findSubscription($event);
        if (! $subscription instanceof Subscription) {
            return;
        }

        $subscription->update([
            'current_period_start' => $this->fromTimestamp($event['purchased_at_ms'] ?? $event['purchase_date_ms'] ?? $event['start_at'] ?? $event['period_start']),
            'current_period_end' => $this->fromTimestamp($event['expiration_at_ms'] ?? $event['expiration_at'] ?? $event['period_end']),
        ]);
    }

    private function handleExpiration(array $event): void
    {
        $subscription = $this->findSubscription($event);
        if (! $subscription instanceof Subscription) {
            return;
        }

        $wasLive = ! in_array($subscription->status, ['expired', 'canceled'], true);

        $subscription->update([
            'status' => 'expired',
            'ends_at' => $this->fromTimestamp($event['expiration_at_ms'] ?? $event['expiration_at'] ?? null) ?? $subscription->current_period_end,
        ]);

        if ($wasLive) {
            $this->notifier->ended($subscription, ($event['expiration_reason'] ?? null) === 'BILLING_ERROR'
                ? Update::ENDED_PAYMENT_FAILED
                : Update::ENDED_PERIOD_OVER);
        }
    }

    private function handleTransfer(array $event): void
    {
        $from = $event['transferred_from'] ?? [];
        $to = $event['transferred_to'] ?? [];

        if (empty($from) || empty($to)) {
            return;
        }

        $targetUser = $this->resolveUserByIdentifier($to[0]);
        if (! $targetUser instanceof User) {
            return;
        }

        Subscription::whereIn('provider_customer_id', $from)
            ->where('platform', 'revenuecat')
            ->update(['user_id' => $targetUser->id, 'provider_customer_id' => $to[0]]);
    }

    private function upsertSubscription(array $event, User $user, string $status): Subscription
    {
        $providerId = $event['original_transaction_id'] ?? $event['transaction_id'] ?? null;
        $plan = $this->resolvePlan($event);
        $appUserId = $event['app_user_id'] ?? null;

        if (in_array($status, ['active', 'trialing'], true)) {
            // Only other store subscriptions: a Stripe subscription keeps billing until it is cancelled in Stripe.
            Subscription::where('user_id', $user->id)
                ->where('platform', 'revenuecat')
                ->whereIn('status', ['active', 'trialing'])
                ->where(function ($query) use ($providerId): void {
                    $query->where('provider_subscription_id', '!=', $providerId)
                        ->orWhereNull('provider_subscription_id');
                })
                ->update([
                    'status' => 'canceled',
                    'ends_at' => now(),
                ]);
        }

        return Subscription::updateOrCreate(
            [
                'provider_subscription_id' => $providerId,
                'platform' => 'revenuecat',
            ],
            [
                'user_id' => $user->id,
                'plan_id' => $plan?->id,
                'provider_customer_id' => $appUserId,
                'product_id' => $event['product_id'] ?? null,
                'status' => $status,
                'store' => $event['store'] ?? null,
                'current_period_start' => $this->fromTimestamp($event['event_timestamp_ms'] ?? $event['event_timestamp'] ?? $event['purchased_at_ms'] ?? $event['purchase_date_ms'] ?? $event['purchase_date'] ?? null),
                'current_period_end' => $this->fromTimestamp($event['expiration_at_ms'] ?? $event['expiration_at'] ?? null),
                'cancel_at_period_end' => false,
                'canceled_at' => null,
                'ends_at' => null,
            ],
        );
    }

    private function recordTransaction(array $event, Subscription $subscription, string $status): ?Transaction
    {
        $transactionId = $event['transaction_id'] ?? null;
        if (! $transactionId) {
            return null;
        }

        // RevenueCat sends `price` already converted to USD, and the price the buyer paid in their
        // own currency separately. Revenue is reported in USD, so `amount` takes the USD price.
        $usdPrice = $event['price'] ?? null;
        $localCurrency = strtolower((string) ($event['currency'] ?? Transaction::REPORTING_CURRENCY));
        $purchasedAtMs = $event['purchased_at_ms'] ?? $event['event_timestamp_ms'] ?? null;

        return Transaction::updateOrCreate(
            ['provider_transaction_id' => $transactionId],
            [
                'user_id' => $subscription->user_id,
                'plan_id' => $subscription->plan_id,
                'subscription_id' => $subscription->id,
                'amount' => (float) ($usdPrice ?? $event['price_in_purchased_currency'] ?? 0),
                // Without a USD price the local one is all we have: keep its currency so it is never counted as USD.
                'currency' => $usdPrice !== null ? Transaction::REPORTING_CURRENCY : $localCurrency,
                'original_amount' => isset($event['price_in_purchased_currency']) ? (float) $event['price_in_purchased_currency'] : null,
                'original_currency' => $localCurrency,
                'status' => $status,
                'refunded_amount' => 0,
                'paid_at' => is_numeric($purchasedAtMs) ? Carbon::createFromTimestampMs((int) $purchasedAtMs) : now(),
            ],
        );
    }

    private function findSubscription(array $event): ?Subscription
    {
        $providerId = $event['original_transaction_id'] ?? $event['transaction_id'] ?? null;

        if ($providerId) {
            $subscription = Subscription::where('provider_subscription_id', $providerId)
                ->where('platform', 'revenuecat')
                ->first();

            if ($subscription) {
                return $subscription;
            }
        }

        $appUserId = $event['app_user_id'] ?? null;
        $productId = $event['product_id'] ?? null;

        if ($appUserId && $productId) {
            return Subscription::where('provider_customer_id', $appUserId)
                ->where('product_id', $productId)
                ->where('platform', 'revenuecat')
                ->latest()
                ->first();
        }

        return null;
    }

    private function resolveUser(array $event, array $payload): ?User
    {
        $appUserId = $event['app_user_id'] ?? $payload['subscriber']['app_user_id'] ?? null;

        return $this->resolveUserByIdentifier($appUserId);
    }

    private function resolveUserByIdentifier(?string $appUserId): ?User
    {
        if (! $appUserId) {
            return null;
        }

        if (config('revenuecat.app_user_id_strategy') === 'email') {
            return User::where('email', $appUserId)->first();
        }

        return User::find($appUserId);
    }

    private function resolvePlan(array $event): ?Plan
    {
        $productId = $event['product_id'] ?? null;
        if (! $productId) {
            return null;
        }

        return Plan::where('revenuecat_store_identifier_ios', $productId)
            ->orWhere('revenuecat_store_identifier_android', $productId)
            ->first();
    }

    private function fromTimestamp(mixed $value): ?Carbon
    {
        if (! $value) {
            return null;
        }

        if (is_numeric($value)) {
            return Carbon::createFromTimestampMs((int) $value);
        }

        return Carbon::parse($value);
    }
}
