<?php

namespace App\Services\Billing;

use App\Models\AdCampaign;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\SubscriptionUpdateNotification as Update;
use App\Services\Advertising\BoostQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\InvalidRequestException;

/**
 * Keeps our records in step with App Store and Google Play subscriptions, as RevenueCat reports them.
 *
 * @see https://www.revenuecat.com/docs/integrations/webhooks/event-types-and-fields
 */
class RevenueCatWebhookService
{
    /** Stripe statuses that still bill the member or will retry a charge. */
    private const BILLING_STRIPE_STATUSES = ['active', 'trialing', 'past_due', 'unpaid'];

    public function __construct(
        private readonly SubscriptionNotifier $notifier,
        private readonly StripeService $stripe,
    ) {}

    public function handle(array $payload): void
    {
        $event = $payload['event'] ?? [];
        $type = $event['type'] ?? null;

        if ($this->isIgnoredSandboxEvent($event)) {
            return;
        }

        match ($type) {
            'INITIAL_PURCHASE' => $this->handleInitialPurchase($event, $payload),
            'RENEWAL' => $this->handleRenewal($event, $payload),
            'CANCELLATION' => $this->handleCancellation($event),
            'UNCANCELLATION' => $this->handleUncancellation($event),
            'NON_RENEWING_PURCHASE' => $this->handleNonRenewingPurchase($event, $payload),
            'BILLING_ISSUE' => $this->handleBillingIssue($event),
            'EXPIRATION' => $this->handleExpiration($event),
            'SUBSCRIPTION_EXTENDED' => $this->handleExtension($event),
            'REFUND_REVERSED' => $this->handleRefundReversed($event),
            'TRANSFER' => $this->handleTransfer($event),
            // Not RevenueCat event types today; kept so an older or hand-sent event still works.
            'REFUND' => $this->handleRefund($event),
            'SUBSCRIPTION_PERIOD_CHANGED' => $this->handleExtension($event),
            // Informational only: a pause is scheduled for the end of the period (EXPIRATION ends
            // access then), and a product change takes effect with the next RENEWAL or INITIAL_PURCHASE.
            'SUBSCRIPTION_PAUSED', 'PRODUCT_CHANGE' => null,
            default => null,
        };
    }

    /**
     * TestFlight and App Review purchases are free: in production they must not unlock a paid plan,
     * unless this server is a staging copy set up to test the app.
     */
    private function isIgnoredSandboxEvent(array $event): bool
    {
        return strtoupper((string) ($event['environment'] ?? '')) === 'SANDBOX'
            && app()->isProduction()
            && ! config('revenuecat.accept_sandbox');
    }

    private function handleInitialPurchase(array $event, array $payload): void
    {
        $user = $this->resolveUser($event, $payload);
        if (! $user instanceof User) {
            return;
        }

        // A retried delivery older than what we already applied, or one from before the plan was
        // refunded or ended, must not open it again: the payment is still recorded.
        $existing = $this->findSubscriptionByProviderId($event);
        if ($existing instanceof Subscription && $this->isStaleEvent($existing, $event, reopens: true)) {
            $this->recordTransaction($event, $existing, 'succeeded');

            return;
        }

        $isTrial = ($event['period_type'] ?? null) === 'TRIAL' || ! empty($event['is_trial_period']);
        $subscription = $this->upsertSubscription($event, $user, $isTrial ? 'trialing' : 'active');

        $payment = $this->recordTransaction($event, $subscription, 'succeeded');
        $this->notifier->started($subscription->load('plan', 'user'), $payment);

        $this->stopWebBilling($subscription);
    }

    private function handleRenewal(array $event, array $payload): void
    {
        $user = $this->resolveUser($event, $payload);
        if (! $user instanceof User) {
            return;
        }

        $existing = $this->findSubscriptionByProviderId($event);
        if ($existing instanceof Subscription && $this->isStaleEvent($existing, $event, reopens: true)) {
            $this->recordTransaction($event, $existing, 'succeeded');

            return;
        }

        $subscription = $this->upsertSubscription($event, $user, 'active');

        $payment = $this->recordTransaction($event, $subscription, 'succeeded');
        if ($payment instanceof Transaction) {
            $this->notifier->renewed($subscription->load('plan', 'user'), $payment);
        }

        // The store can collect a failed renewal late, after the member started paying on the web.
        $this->stopWebBilling($subscription);
    }

    private function handleCancellation(array $event): void
    {
        $reason = $event['cancel_reason'] ?? null;

        // RevenueCat reports a refund as a cancellation by customer support.
        if ($reason === 'CUSTOMER_SUPPORT') {
            $this->handleRefund($event);

            return;
        }

        // A failed renewal also arrives as a cancellation. The store is still retrying it:
        // BILLING_ISSUE starts the grace period and EXPIRATION ends it, so nothing changes here.
        if ($reason === 'BILLING_ERROR') {
            return;
        }

        $subscription = $this->findSubscription($event);
        if (! $subscription instanceof Subscription || $this->isStaleEvent($subscription, $event)) {
            return;
        }

        // CANCELLATION means auto-renew was turned off: the member keeps what they paid for
        // until it expires, and EXPIRATION ends it.
        $subscription->update($this->withEventTime($event, [
            'cancel_at_period_end' => true,
            'canceled_at' => now(),
            'ends_at' => $this->fromTimestamp($event['expiration_at_ms'] ?? $event['expiration_at'] ?? $event['cancel_at'] ?? null) ?? $subscription->current_period_end,
        ]));

        $this->notifier->cancellationScheduled($subscription, Update::BY_STORE);
    }

    private function handleUncancellation(array $event): void
    {
        $subscription = $this->findSubscription($event);
        if (! $subscription instanceof Subscription || $this->isStaleEvent($subscription, $event, reopens: true)) {
            return;
        }

        $subscription->update($this->withEventTime($event, [
            'cancel_at_period_end' => false,
            'canceled_at' => null,
            'ends_at' => null,
        ]));

        $this->notifier->resumed($subscription, Update::BY_STORE);
    }

    /**
     * A one-time purchase. Boosts are one-time purchases too, and they are activated by the app
     * through the boost endpoint, which verifies them. Only a product a plan uses becomes a plan here.
     */
    private function handleNonRenewingPurchase(array $event, array $payload): void
    {
        if (! $this->resolvePlan($event) instanceof Plan) {
            return;
        }

        $user = $this->resolveUser($event, $payload);
        if (! $user instanceof User) {
            return;
        }

        $subscription = $this->upsertSubscription($event, $user, 'active');
        $this->recordTransaction($event, $subscription, 'succeeded');
        $this->stopWebBilling($subscription);
    }

    private function handleBillingIssue(array $event): void
    {
        $subscription = $this->findSubscription($event);
        if (! $subscription instanceof Subscription || $this->isStaleEvent($subscription, $event, reopens: true)) {
            return;
        }

        $subscription->update($this->withEventTime($event, [
            'status' => 'past_due',
            // The app keeps the plan through the store's grace period, so the website does too.
            'store_grace_ends_at' => $this->fromTimestamp($event['grace_period_expiration_at_ms'] ?? null),
        ]));

        $this->notifier->paymentFailed($subscription, (string) ($event['id'] ?? $event['transaction_id'] ?? ''));
    }

    /**
     * A refund ends the plan when the store takes the access back (the usual case). A refund that
     * leaves access until a later date ends it then.
     */
    private function handleRefund(array $event): void
    {
        $transactionId = $event['transaction_id'] ?? null;

        $transaction = $transactionId ? Transaction::where('provider_transaction_id', $transactionId)->first() : null;
        $wasRefunded = $transaction?->status === 'refunded';
        $transaction?->update([
            'status' => 'refunded',
            'refunded_amount' => $transaction->amount,
            'refunded_at' => $transaction->refunded_at ?? now(),
        ]);

        if ($transaction?->ad_campaign_id !== null) {
            // A boost bought in the app and refunded by the store stops showing; boosts queued behind it move up.
            $campaign = $transaction->adCampaign;

            if ($campaign instanceof AdCampaign) {
                $startsAt = $campaign->starts_at?->copy();
                $endsAt = $campaign->ends_at?->copy();

                if ($campaign->cancelForRefund()) {
                    BoostQueue::closeGapAfterRefund($campaign, $startsAt, $endsAt);
                }
            }

            return;
        }

        $subscription = $this->findSubscription($event);
        $endedNow = false;

        if ($subscription instanceof Subscription
            && ! in_array($subscription->status, ['canceled', 'expired'], true)
            && ! $this->isStaleEvent($subscription, $event)) {
            $accessEndsAt = $this->fromTimestamp($event['expiration_at_ms'] ?? null);

            if ($accessEndsAt instanceof Carbon && $accessEndsAt->isFuture()) {
                $subscription->update($this->withEventTime($event, [
                    'cancel_at_period_end' => true,
                    'canceled_at' => now(),
                    'ends_at' => $accessEndsAt,
                ]));
            } else {
                $wasLive = $subscription->grantsAccess() || in_array($subscription->status, ['past_due', 'paused'], true);
                $subscription->update($this->withEventTime($event, [
                    'status' => 'canceled',
                    'cancel_at_period_end' => false,
                    'canceled_at' => now(),
                    'ends_at' => now(),
                ]));
                $endedNow = $wasLive;
            }
        }

        if ($transaction instanceof Transaction && $transaction->subscription_id !== null && ! $wasRefunded) {
            $this->notifier->refunded($transaction);
        }
        if ($subscription instanceof Subscription && $endedNow) {
            $this->notifier->ended($subscription, Update::ENDED_REFUNDED);
        }
    }

    /** The store took back a refund: the payment counts again, and so does the access it paid for. */
    private function handleRefundReversed(array $event): void
    {
        $transactionId = $event['transaction_id'] ?? null;
        $transaction = $transactionId ? Transaction::where('provider_transaction_id', $transactionId)->first() : null;

        $transaction?->update([
            'status' => 'succeeded',
            'refunded_amount' => 0,
            'refunded_at' => null,
        ]);

        $subscription = $this->findSubscription($event);
        $expiresAt = $this->fromTimestamp($event['expiration_at_ms'] ?? null);

        if ($subscription instanceof Subscription && $expiresAt instanceof Carbon && $expiresAt->isFuture()
            && ! $this->isStaleEvent($subscription, $event)) {
            $subscription->update($this->withEventTime($event, [
                'status' => 'active',
                'current_period_end' => $expiresAt,
                'cancel_at_period_end' => false,
                'canceled_at' => null,
                'ends_at' => null,
            ]));
        }
    }

    /** The store moved the end of the current period (an extension, or a corrected date). */
    private function handleExtension(array $event): void
    {
        $subscription = $this->findSubscription($event);
        $expiresAt = $this->fromTimestamp($event['expiration_at_ms'] ?? $event['expiration_at'] ?? $event['period_end'] ?? null);

        if (! $subscription instanceof Subscription || ! $expiresAt instanceof Carbon || $this->isStaleEvent($subscription, $event)) {
            return;
        }

        $changes = $this->withEventTime($event, ['current_period_end' => $expiresAt]);

        // A member who turned off auto-renew keeps the plan until the new end.
        if ($subscription->cancel_at_period_end) {
            $changes['ends_at'] = $expiresAt;
        }

        $subscription->update($changes);
    }

    private function handleExpiration(array $event): void
    {
        $subscription = $this->findSubscription($event);
        if (! $subscription instanceof Subscription || $this->isStaleEvent($subscription, $event)) {
            return;
        }

        $reason = $event['expiration_reason'] ?? null;
        $endsAt = $this->fromTimestamp($event['expiration_at_ms'] ?? $event['expiration_at'] ?? null) ?? $subscription->current_period_end ?? now();

        // A Google Play pause has started: the plan comes back with the RENEWAL when it resumes.
        if ($reason === 'SUBSCRIPTION_PAUSED') {
            $subscription->update($this->withEventTime($event, ['status' => 'paused', 'ends_at' => $endsAt]));

            return;
        }

        $wasLive = ! in_array($subscription->status, ['expired', 'canceled'], true);

        $subscription->update($this->withEventTime($event, [
            'status' => 'expired',
            'ends_at' => $endsAt,
        ]));

        if ($wasLive) {
            $this->notifier->ended($subscription, $reason === 'BILLING_ERROR'
                ? Update::ENDED_PAYMENT_FAILED
                : Update::ENDED_PERIOD_OVER);
        }
    }

    private function handleTransfer(array $event): void
    {
        $from = array_values(array_filter((array) ($event['transferred_from'] ?? [])));
        $to = array_values(array_filter((array) ($event['transferred_to'] ?? [])));

        if ($from === [] || $to === []) {
            return;
        }

        // The new owner may be listed under an anonymous id next to ours: use the one we know.
        foreach ($to as $identifier) {
            $targetUser = $this->resolveUserByIdentifier((string) $identifier);

            if ($targetUser instanceof User) {
                Subscription::whereIn('provider_customer_id', $from)
                    ->where('platform', 'revenuecat')
                    ->update(['user_id' => $targetUser->id, 'provider_customer_id' => (string) $identifier]);

                return;
            }
        }
    }

    /**
     * The member now pays the App Store or Google Play for a plan, so a web subscription must not
     * bill them as well. One whose renewal is unpaid ends now and the unpaid invoice is dropped;
     * one that is paid up stops renewing and keeps the time already paid for. The store
     * subscription cannot be stopped from here, so it is always the web one that gives way.
     */
    private function stopWebBilling(Subscription $storeSubscription): void
    {
        if (! $storeSubscription->grantsAccess()) {
            return;
        }

        $webSubscriptions = Subscription::query()
            ->where('user_id', $storeSubscription->user_id)
            ->where('platform', 'stripe')
            ->whereNotNull('provider_subscription_id')
            ->whereIn('status', self::BILLING_STRIPE_STATUSES)
            ->with(['plan', 'user'])
            ->get();

        foreach ($webSubscriptions as $webSubscription) {
            $store = $this->storeName($storeSubscription);

            try {
                if (in_array($webSubscription->status, ['past_due', 'unpaid'], true)) {
                    $this->stripe->endUnpaidSubscription((string) $webSubscription->provider_subscription_id);
                    $webSubscription->update([
                        'status' => 'canceled',
                        'cancel_at_period_end' => false,
                        'canceled_at' => now(),
                        'ends_at' => now(),
                    ]);
                    $this->notifier->ended($webSubscription, Update::ENDED_REPLACED_BY_STORE, ['store' => $store]);

                    continue;
                }

                if ($webSubscription->cancel_at_period_end) {
                    continue;
                }

                $this->stripe->cancelSubscription((string) $webSubscription->provider_subscription_id, true);
                $webSubscription->update([
                    'cancel_at_period_end' => true,
                    'canceled_at' => now(),
                    'ends_at' => $webSubscription->current_period_end,
                ]);
                $this->notifier->cancellationScheduled($webSubscription, Update::BY_STORE_SWITCH, ['store' => $store]);
            } catch (InvalidRequestException $e) {
                // Already gone from Stripe: nothing is left to bill.
                Log::warning('A web subscription to stop for a store purchase was not found in Stripe.', [
                    'subscription_id' => $webSubscription->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function upsertSubscription(array $event, User $user, string $status): Subscription
    {
        $providerId = $event['original_transaction_id'] ?? $event['transaction_id'] ?? null;
        $plan = $this->resolvePlan($event);
        $appUserId = $event['app_user_id'] ?? null;

        if (! $plan instanceof Plan) {
            Log::error('RevenueCat sent a purchase of a product that no plan uses. Add its store identifier to the plan.', [
                'product_id' => $event['product_id'] ?? null,
                'user_id' => $user->id,
            ]);
        }

        if (in_array($status, ['active', 'trialing'], true)) {
            // Only other store subscriptions here: stopWebBilling() deals with a web subscription in Stripe.
            Subscription::where('user_id', $user->id)
                ->where('platform', 'revenuecat')
                ->whereIn('status', ['active', 'trialing', 'past_due'])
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
                'current_period_start' => $this->fromTimestamp($event['purchased_at_ms'] ?? $event['purchase_date_ms'] ?? $event['purchase_date'] ?? $event['event_timestamp_ms'] ?? $event['event_timestamp'] ?? null),
                'current_period_end' => $this->fromTimestamp($event['expiration_at_ms'] ?? $event['expiration_at'] ?? null),
                'cancel_at_period_end' => false,
                'canceled_at' => null,
                'ends_at' => null,
                ...$this->withEventTime($event, []),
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

        // A retried purchase or renewal event must not turn a refunded payment back into a paid one.
        $existing = Transaction::where('provider_transaction_id', $transactionId)->first();
        if ($existing instanceof Transaction && Transaction::paymentStage($status) < Transaction::paymentStage($existing->status)) {
            return $existing;
        }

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

    /**
     * When RevenueCat created the event. RevenueCat retries failed deliveries and the queue may
     * run events side by side, so they can be handled out of order.
     */
    private function eventTime(array $event): ?Carbon
    {
        $milliseconds = $event['event_timestamp_ms'] ?? null;

        return is_numeric($milliseconds) ? Carbon::createFromTimestampMs((int) $milliseconds) : null;
    }

    /**
     * An event older than the last one applied to this subscription must not undo what the newer
     * one did. With $reopens, an event that would make the plan live again is also stale when it
     * is from before the plan was refunded, canceled or expired.
     */
    private function isStaleEvent(Subscription $subscription, array $event, bool $reopens = false): bool
    {
        $eventAt = $this->eventTime($event);

        if (! $eventAt instanceof Carbon) {
            return false;
        }

        // Whole seconds: the column keeps no milliseconds.
        if ($subscription->store_event_at !== null && $eventAt->getTimestamp() < $subscription->store_event_at->getTimestamp()) {
            return true;
        }

        if (! $reopens || ! in_array($subscription->status, ['canceled', 'expired'], true)) {
            return false;
        }

        $endedAt = collect([$subscription->ends_at, $subscription->canceled_at])->filter()->max();

        return $endedAt !== null && $eventAt->lessThanOrEqualTo($endedAt);
    }

    /**
     * The changes, plus the time of the event they come from (see isStaleEvent).
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function withEventTime(array $event, array $changes): array
    {
        $eventAt = $this->eventTime($event);

        return $eventAt instanceof Carbon ? [...$changes, 'store_event_at' => $eventAt] : $changes;
    }

    private function findSubscriptionByProviderId(array $event): ?Subscription
    {
        $providerId = $event['original_transaction_id'] ?? $event['transaction_id'] ?? null;

        return $providerId
            ? Subscription::where('provider_subscription_id', $providerId)->where('platform', 'revenuecat')->first()
            : null;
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

    /**
     * The member the event is about. A purchase made before signing in to the app is first
     * recorded under an anonymous id; our id is then the original id or one of the aliases.
     */
    private function resolveUser(array $event, array $payload): ?User
    {
        $candidates = array_merge(
            [$event['app_user_id'] ?? null, $event['original_app_user_id'] ?? null],
            (array) ($event['aliases'] ?? []),
            [$payload['subscriber']['app_user_id'] ?? null],
        );

        foreach ($candidates as $candidate) {
            $user = is_string($candidate) ? $this->resolveUserByIdentifier($candidate) : null;

            if ($user instanceof User) {
                return $user;
            }
        }

        return null;
    }

    private function resolveUserByIdentifier(?string $appUserId): ?User
    {
        if (! $appUserId) {
            return null;
        }

        if (config('revenuecat.app_user_id_strategy') === 'email') {
            return User::where('email', $appUserId)->first();
        }

        // Anonymous RevenueCat ids ($RCAnonymousID:...) are never one of our user ids.
        return ctype_digit($appUserId) ? User::find((int) $appUserId) : null;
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

    private function storeName(Subscription $subscription): string
    {
        return strtoupper((string) $subscription->store) === 'PLAY_STORE' ? 'Google Play' : 'the App Store';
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
