<?php

namespace App\Services\Billing;

use App\Models\AdCampaign;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Notifications\SubscriptionUpdateNotification as Update;
use App\Services\Advertising\BoostQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use Stripe\StripeObject;

class BillingWebhookService
{
    public function __construct(
        private readonly StripeService $stripe,
        private readonly SubscriptionNotifier $notifier,
    ) {}

    public function handleCheckoutCompleted(StripeObject $session): void
    {
        $session = $this->stripe->retrieveSession($session->id);

        $userId = $session->client_reference_id ?: data_get($session->metadata, 'user_id');
        $plan = Plan::find(data_get($session->metadata, 'plan_id'))
            ?? Plan::where('stripe_price_id', $this->priceIdFromSession($session))->first();

        if (! $userId || ! $plan) {
            return;
        }

        $stripeSubscription = $session->subscription;

        if (! $stripeSubscription?->id) {
            return;
        }

        $priceId = $this->normalizeId(data_get($stripeSubscription, 'items.data.0.price.id')) ?? $plan->stripe_price_id;
        $productId = $this->normalizeId(data_get($stripeSubscription, 'items.data.0.price.product')) ?? $plan->stripe_product_id;

        // latest_invoice is only an id now (it is not expanded): data_get then finds nothing.
        $invoicePaymentIntent = data_get($stripeSubscription, 'latest_invoice.payment_intent');
        $paymentIntent = $session->payment_intent
            ?? (is_object($invoicePaymentIntent) ? $invoicePaymentIntent : null)
            ?? $this->stripe->findPaymentIntentBySession($session->id, (string) $session->customer);

        [$periodStart, $periodEnd] = $this->stripe->periodDatesFromSubscription($stripeSubscription);

        $subscription = Subscription::updateOrCreate(
            [
                'provider_subscription_id' => $stripeSubscription?->id,
                'platform' => 'stripe',
            ],
            [
                'user_id' => (int) $userId,
                'plan_id' => $plan->id,
                'provider_customer_id' => $session->customer,
                'product_id' => $productId,
                'price_id' => $priceId,
                'status' => 'active',
                'current_period_start' => $periodStart,
                'current_period_end' => $periodEnd,
                'cancel_at_period_end' => (bool) $stripeSubscription?->cancel_at_period_end,
                'canceled_at' => null,
                'ends_at' => null,
            ],
        );

        $this->upsertTransaction([
            'provider_transaction_id' => $paymentIntent?->id,
            'checkout_session_id' => $session->id,
            'user_id' => $subscription->user_id,
            'plan_id' => $plan->id,
            'subscription_id' => $subscription->id,
            'amount' => ($session->amount_total ?? 0) / 100,
            'currency' => $session->currency ?? 'usd',
            'card_brand' => data_get($paymentIntent, 'payment_method.card.brand'),
            'card_last4' => data_get($paymentIntent, 'payment_method.card.last4'),
            'status' => 'succeeded',
            'refunded_amount' => 0,
            'paid_at' => now(),
        ]);
    }

    /**
     * @param  int|null  $eventCreatedAt  When Stripe created the event (Unix time): events can arrive out of order.
     */
    public function handleSubscriptionUpdated(StripeObject $stripeSubscription, ?int $eventCreatedAt = null): void
    {
        $subscription = $this->syncSubscriptionFromStripe($stripeSubscription);

        if (! $subscription instanceof Subscription || $this->isStaleEvent($subscription, $stripeSubscription, $eventCreatedAt)) {
            return;
        }

        [$periodStart, $periodEnd] = $this->stripe->periodDatesFromSubscription($stripeSubscription);

        $wasCanceling = (bool) $subscription->cancel_at_period_end;

        $subscription->update([
            'status' => $stripeSubscription->status ?? $subscription->status,
            'current_period_start' => $periodStart,
            'current_period_end' => $periodEnd,
            'cancel_at_period_end' => (bool) $stripeSubscription->cancel_at_period_end,
            'canceled_at' => $this->fromTimestamp(data_get($stripeSubscription, 'canceled_at')),
            'ends_at' => $this->fromTimestamp(data_get($stripeSubscription, 'ended_at')),
            'stripe_event_at' => $this->fromTimestamp($eventCreatedAt) ?? $subscription->stripe_event_at,
        ]);

        // Our own API already sent these; this catches changes made in the Stripe dashboard.
        if ($subscription->isActive() && $wasCanceling !== (bool) $subscription->cancel_at_period_end) {
            $subscription->cancel_at_period_end
                ? $this->notifier->cancellationScheduled($subscription, Update::BY_SYSTEM)
                : $this->notifier->resumed($subscription, Update::BY_SYSTEM);
        }

        $priceId = $this->normalizeId(data_get($stripeSubscription, 'items.data.0.price.id'));
        $productId = $this->normalizeId(data_get($stripeSubscription, 'items.data.0.price.product'));

        if ($priceId) {
            $data = [
                'price_id' => $priceId,
                'product_id' => $productId,
            ];

            $plan = Plan::where('stripe_price_id', $priceId)->first();
            if ($plan) {
                $data['plan_id'] = $plan->id;
            }

            $subscription->update($data);
        }
    }

    public function handleSubscriptionDeleted(StripeObject $stripeSubscription, ?int $eventCreatedAt = null): void
    {
        $subscription = Subscription::where('provider_subscription_id', $stripeSubscription->id)
            ->where('platform', 'stripe')
            ->first();

        if (! $subscription) {
            return;
        }

        $previousStatus = $subscription->status;
        $wasCanceling = (bool) $subscription->cancel_at_period_end;

        $subscription->update([
            'status' => 'canceled',
            'canceled_at' => $this->fromTimestamp($stripeSubscription->canceled_at ?? null) ?? now(),
            'ends_at' => $this->fromTimestamp($stripeSubscription->ended_at ?? null) ?? now(),
            'cancel_at_period_end' => false,
            'stripe_event_at' => $this->fromTimestamp($eventCreatedAt) ?? $subscription->stripe_event_at,
        ]);

        // An end we caused ourselves (an admin's "cancel now") was already announced.
        if (in_array($previousStatus, ['active', 'trialing', 'past_due', 'unpaid'], true)) {
            $this->notifier->ended($subscription, match (true) {
                $wasCanceling => Update::ENDED_PERIOD_OVER,
                in_array($previousStatus, ['past_due', 'unpaid'], true) => Update::ENDED_PAYMENT_FAILED,
                default => Update::ENDED_PERIOD_OVER,
            });
        }
    }

    public function handlePaymentIntentFailed(StripeObject $paymentIntent): void
    {
        $subscription = $this->resolveSubscriptionForPaymentIntent($paymentIntent);

        if (! $subscription instanceof Subscription) {
            return;
        }

        $this->upsertTransaction([
            'provider_transaction_id' => $paymentIntent->id,
            'user_id' => $subscription->user_id,
            'plan_id' => $subscription->plan_id,
            'subscription_id' => $subscription->id,
            'amount' => ($paymentIntent->amount ?? 0) / 100,
            'currency' => $paymentIntent->currency ?? 'usd',
            'card_brand' => data_get($paymentIntent, 'payment_method.card.brand'),
            'card_last4' => data_get($paymentIntent, 'payment_method.card.last4'),
            'status' => 'failed',
            'refunded_amount' => 0,
        ]);
    }

    public function handleChargeRefunded(StripeObject $charge): void
    {
        $refundedCents = (int) ($charge->amount_refunded ?? 0);
        // A partial refund keeps the rest of the payment as revenue.
        $refundStatus = $refundedCents >= (int) ($charge->amount ?? 0) ? 'refunded' : 'partially_refunded';

        $transaction = Transaction::where('provider_transaction_id', $charge->payment_intent)->first();

        if (! $transaction) {
            $paymentIntent = $charge->payment_intent
                ? $this->stripe->retrievePaymentIntent($charge->payment_intent)
                : null;

            $subscription = $paymentIntent instanceof PaymentIntent
                ? $this->resolveSubscriptionForPaymentIntent($paymentIntent)
                : null;

            if (! $subscription instanceof Subscription) {
                return;
            }

            $this->upsertTransaction([
                'provider_transaction_id' => $charge->payment_intent,
                'user_id' => $subscription->user_id,
                'plan_id' => $subscription->plan_id,
                'subscription_id' => $subscription->id,
                'amount' => ($charge->amount ?? $refundedCents) / 100,
                'currency' => $charge->currency ?? 'usd',
                'card_brand' => data_get($paymentIntent, 'payment_method.card.brand'),
                'card_last4' => data_get($paymentIntent, 'payment_method.card.last4'),
                'status' => $refundStatus,
                'refunded_amount' => $refundedCents / 100,
                'refunded_at' => now(),
            ]);

            return;
        }

        $transaction->update([
            'status' => $refundStatus,
            'refunded_amount' => $refundedCents / 100,
            'refunded_at' => now(),
        ]);

        if ($transaction->subscription_id !== null) {
            if ($refundStatus === 'refunded') {
                $this->endAccessForFullRefund($transaction);
            }

            $this->notifier->refunded($transaction);
        }

        // A boost paid back in full stops showing; a partial refund keeps it running.
        if ($transaction->ad_campaign_id !== null && $refundStatus === 'refunded') {
            $this->cancelBoostForRefund($transaction->adCampaign);
        }
    }

    /**
     * The boost stops showing now, and any boost of the same item queued behind it moves up into
     * the days it gave back.
     */
    private function cancelBoostForRefund(?AdCampaign $campaign): void
    {
        if (! $campaign instanceof AdCampaign) {
            return;
        }

        $startsAt = $campaign->starts_at?->copy();
        $endsAt = $campaign->ends_at?->copy();

        if ($campaign->cancelForRefund()) {
            BoostQueue::closeGapAfterRefund($campaign, $startsAt, $endsAt);
        }
    }

    /**
     * A full refund of the payment for the current period ends the paid plan now: the member goes
     * back to Basic (the account itself stays) and is not charged again. A partial refund, or a refund
     * of an older period, leaves the plan running.
     */
    private function endAccessForFullRefund(Transaction $transaction): void
    {
        $subscription = $transaction->subscription;

        if (! $subscription instanceof Subscription
            || $subscription->platform !== 'stripe'
            || ! in_array($subscription->status, ['active', 'trialing', 'past_due', 'unpaid'], true)) {
            return;
        }

        $coversCurrentPeriod = $transaction->period_end !== null
            ? $transaction->period_end->isFuture()
            : ! $subscription->transactions()
                ->where('id', '>', $transaction->id)
                ->whereIn('status', ['succeeded', 'partially_refunded'])
                ->exists();

        if (! $coversCurrentPeriod) {
            return;
        }

        if ($subscription->provider_subscription_id) {
            try {
                $this->stripe->cancelSubscriptionNow($subscription->provider_subscription_id);
            } catch (ApiErrorException $e) {
                // Already canceled in Stripe, most likely; access still ends here.
                Log::warning('Could not cancel a refunded Stripe subscription.', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);
            }
        }

        // Marked canceled before Stripe's subscription.deleted arrives, so that one sends no second notice.
        $subscription->update([
            'status' => 'canceled',
            'cancel_at_period_end' => false,
            'canceled_at' => now(),
            'ends_at' => now(),
        ]);
    }

    /**
     * @param  bool  $syncSubscription  false when recording an old invoice after the fact: the
     *                                  subscription's state is then taken from Stripe, not from it.
     */
    public function handleInvoicePaid(StripeObject $invoice, bool $syncSubscription = true): void
    {
        $subscription = $this->resolveSubscriptionFromInvoice($invoice);

        if (! $subscription instanceof Subscription) {
            return;
        }

        $paymentIntent = $this->resolvePaymentIntentForInvoice($invoice, $subscription);

        // On a renewal invoice, invoice.period_* is the period that just ended; the subscription
        // line item carries the period that was paid for.
        [$periodStart, $periodEnd] = $this->paidPeriodFromInvoice($invoice);

        $this->upsertTransaction([
            'provider_transaction_id' => $paymentIntent?->id ?? 'inv_'.$invoice->id,
            'provider_invoice_id' => $invoice->id ?? null,
            'user_id' => $subscription->user_id,
            'plan_id' => $subscription->plan_id,
            'subscription_id' => $subscription->id,
            'amount' => ($invoice->amount_paid ?? 0) / 100,
            'currency' => $invoice->currency ?? 'usd',
            'card_brand' => data_get($paymentIntent, 'payment_method.card.brand'),
            'card_last4' => data_get($paymentIntent, 'payment_method.card.last4'),
            'status' => 'succeeded',
            'refunded_amount' => 0,
            // A retried or backfilled event arrives late: the invoice says when it was really paid.
            'paid_at' => $this->fromTimestamp(data_get($invoice, 'status_transitions.paid_at')) ?? now(),
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
        ]);

        if (! $syncSubscription) {
            return;
        }

        $payment = Transaction::where('provider_transaction_id', $paymentIntent?->id ?? 'inv_'.$invoice->id)->first();
        $billingReason = $invoice->billing_reason ?? null;

        // A late invoice.paid (retried after the subscription ended) must not bring it back.
        if ($subscription->status === 'canceled' && $subscription->ends_at?->isPast()) {
            return;
        }

        if (! $periodEnd instanceof Carbon || $periodEnd->lessThanOrEqualTo(now())) {
            $stripeSubscription = $this->stripe->retrieveSubscription((string) $subscription->provider_subscription_id);
            [$periodStart, $periodEnd] = $this->stripe->periodDatesFromSubscription($stripeSubscription);
        }

        // Events can arrive out of order: never move the paid-up date backwards.
        if ($periodEnd instanceof Carbon && $subscription->current_period_end?->greaterThan($periodEnd)) {
            $periodStart = $subscription->current_period_start;
            $periodEnd = $subscription->current_period_end;
        }

        $subscription->update([
            'status' => 'active',
            'current_period_start' => $periodStart,
            'current_period_end' => $periodEnd,
            'canceled_at' => null,
            'ends_at' => null,
        ]);

        if ($billingReason === 'subscription_create') {
            $this->notifier->started($subscription, $payment);
        } elseif ($billingReason === 'subscription_cycle' && $payment instanceof Transaction && (float) $payment->amount > 0) {
            $this->notifier->renewed($subscription, $payment);
        }
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function paidPeriodFromInvoice(StripeObject $invoice): array
    {
        $lines = collect(data_get($invoice, 'lines.data', []))
            ->filter(fn ($line): bool => data_get($line, 'period.end') !== null);

        if ($lines->isNotEmpty()) {
            $latest = $lines->sortByDesc(fn ($line) => (int) data_get($line, 'period.end'))->first();

            return [
                $this->fromTimestamp(data_get($latest, 'period.start')),
                $this->fromTimestamp(data_get($latest, 'period.end')),
            ];
        }

        return [$this->fromTimestamp($invoice->period_start ?? null), $this->fromTimestamp($invoice->period_end ?? null)];
    }

    public function handleInvoicePaymentFailed(StripeObject $invoice): void
    {
        $subscription = $this->resolveSubscriptionFromInvoice($invoice);

        if (! $subscription instanceof Subscription) {
            return;
        }

        $paymentIntent = $this->resolvePaymentIntentForInvoice($invoice, $subscription);

        $this->upsertTransaction([
            'provider_transaction_id' => $paymentIntent?->id ?? 'inv_'.$invoice->id,
            'provider_invoice_id' => $invoice->id ?? null,
            'user_id' => $subscription->user_id,
            'plan_id' => $subscription->plan_id,
            'subscription_id' => $subscription->id,
            'amount' => ($invoice->amount_due ?? 0) / 100,
            'currency' => $invoice->currency ?? 'usd',
            'card_brand' => data_get($paymentIntent, 'payment_method.card.brand'),
            'card_last4' => data_get($paymentIntent, 'payment_method.card.last4'),
            'status' => 'failed',
            'refunded_amount' => 0,
        ]);

        // Only a failed renewal makes a paying member past due. The first invoice also "fails" while
        // the bank's 3D Secure check is pending, and an ended subscription must stay ended.
        $isRenewal = ($invoice->billing_reason ?? null) !== 'subscription_create';
        $alreadyPaid = Transaction::where('provider_transaction_id', $paymentIntent?->id ?? 'inv_'.$invoice->id)
            ->whereIn('status', ['succeeded', 'partially_refunded', 'refunded'])
            ->exists();

        // customer.subscription.updated may have marked it past_due already: Stripe sends the two in any order.
        if ($isRenewal && ! $alreadyPaid && in_array($subscription->status, ['active', 'trialing', 'past_due'], true)) {
            if ($subscription->status !== 'past_due') {
                $subscription->update(['status' => 'past_due']);
            }

            $this->notifier->paymentFailed($subscription, (string) $invoice->id);
        }
    }

    /**
     * An event older than one already applied to this subscription, or one from before it ended
     * that would open it again (Stripe never reopens an ended subscription): retried or late
     * deliveries must not undo a cancel, a resume or the end of a plan.
     */
    private function isStaleEvent(Subscription $subscription, StripeObject $stripeSubscription, ?int $eventCreatedAt): bool
    {
        if ($eventCreatedAt === null) {
            return false;
        }

        if ($subscription->stripe_event_at !== null && $eventCreatedAt < $subscription->stripe_event_at->getTimestamp()) {
            return true;
        }

        $endedAt = $subscription->ends_at ?? $subscription->canceled_at;

        return $subscription->status === 'canceled'
            && ($stripeSubscription->status ?? null) !== 'canceled'
            && $endedAt !== null
            && $eventCreatedAt <= $endedAt->getTimestamp();
    }

    private function syncSubscriptionFromStripe(StripeObject $stripeSubscription): ?Subscription
    {
        $subscription = Subscription::where('provider_subscription_id', $stripeSubscription->id)
            ->where('platform', 'stripe')
            ->first();

        if ($subscription) {
            return $subscription;
        }

        $userId = data_get($stripeSubscription->metadata, 'user_id');
        $plan = Plan::find(data_get($stripeSubscription->metadata, 'plan_id'))
            ?? Plan::where('stripe_price_id', $this->normalizeId(data_get($stripeSubscription, 'items.data.0.price.id')))->first();

        if (! $userId || ! $plan) {
            return null;
        }

        [$periodStart, $periodEnd] = $this->stripe->periodDatesFromSubscription($stripeSubscription);

        return Subscription::create([
            'user_id' => (int) $userId,
            'plan_id' => $plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => $stripeSubscription->id,
            'provider_customer_id' => $stripeSubscription->customer,
            'product_id' => $this->normalizeId(data_get($stripeSubscription, 'items.data.0.price.product')),
            'price_id' => $this->normalizeId(data_get($stripeSubscription, 'items.data.0.price.id')),
            'status' => $stripeSubscription->status ?? 'active',
            'current_period_start' => $periodStart,
            'current_period_end' => $periodEnd,
            'cancel_at_period_end' => (bool) $stripeSubscription->cancel_at_period_end,
        ]);
    }

    private function resolveSubscriptionFromInvoice(StripeObject $invoice): ?Subscription
    {
        $subscriptionId = data_get($invoice, 'subscription')
            ?? data_get($invoice, 'lines.data.0.parent.subscription_item_details.subscription')
            ?? data_get($invoice, 'lines.data.0.subscription');

        if (! $subscriptionId) {
            return null;
        }

        $subscription = Subscription::where('provider_subscription_id', $subscriptionId)
            ->where('platform', 'stripe')
            ->first();

        if ($subscription) {
            return $subscription;
        }

        $stripeSubscription = $this->stripe->retrieveSubscription($subscriptionId);

        return $this->syncSubscriptionFromStripe($stripeSubscription);
    }

    private function resolveSubscriptionForPaymentIntent(StripeObject $paymentIntent): ?Subscription
    {
        $subscriptionId = data_get($paymentIntent, 'subscription');

        if (! $subscriptionId) {
            $orderReference = data_get($paymentIntent, 'payment_details.order_reference');

            if ($orderReference && str_starts_with((string) $orderReference, 'cs_')) {
                $session = $this->stripe->retrieveSession((string) $orderReference);
                $subscriptionId = $session->subscription?->id;
            }
        }

        if (! $subscriptionId) {
            return null;
        }

        $subscription = Subscription::where('provider_subscription_id', $subscriptionId)
            ->where('platform', 'stripe')
            ->first();

        if ($subscription) {
            return $subscription;
        }

        return $this->syncSubscriptionFromStripe(
            $this->stripe->retrieveSubscription($subscriptionId),
        );
    }

    private function resolvePaymentIntentForInvoice(StripeObject $invoice, Subscription $subscription): ?PaymentIntent
    {
        if ($paymentIntentId = data_get($invoice, 'payment_intent')) {
            return $this->stripe->retrievePaymentIntent((string) $paymentIntentId);
        }

        if ($invoice->id ?? null) {
            try {
                if ($paymentIntentId = $this->stripe->paymentIntentIdForInvoice((string) $invoice->id)) {
                    return $this->stripe->retrievePaymentIntent($paymentIntentId);
                }
            } catch (ApiErrorException) {
                // Fall back to matching the payment intent's order reference below.
            }
        }

        return $this->stripe->findPaymentIntentBySession(
            (string) $invoice->id,
            (string) $subscription->provider_customer_id,
        );
    }

    private function upsertTransaction(array $data): void
    {
        $providerTransactionId = $data['provider_transaction_id'] ?? null;

        if (! $providerTransactionId) {
            return;
        }

        // Stripe does not deliver events in order and retries failed deliveries, so a late
        // "payment failed" can arrive after the payment went through, or "paid" after a refund:
        // the status only moves forward (see Transaction::recordForProvider).
        Transaction::recordForProvider((string) $providerTransactionId, $data);
    }

    private function priceIdFromSession(StripeObject $session): ?string
    {
        return $this->normalizeId(data_get($session, 'subscription.items.data.0.price.id'))
            ?? $this->normalizeId(data_get($session, 'line_items.data.0.price.id'));
    }

    private function normalizeId(mixed $value): ?string
    {
        if ($value instanceof StripeObject && isset($value->id)) {
            return $value->id;
        }

        return is_string($value) ? $value : null;
    }

    private function fromTimestamp(?int $timestamp): ?Carbon
    {
        return $timestamp ? now()->createFromTimestamp($timestamp) : null;
    }
}
