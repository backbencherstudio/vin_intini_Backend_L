<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use App\Models\Transaction;
use App\Notifications\SubscriptionUpdateNotification as Update;
use App\Services\Billing\BillingWebhookService;
use App\Services\Billing\StripeService;
use App\Services\Billing\SubscriptionNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\InvalidRequestException;

/**
 * Webhooks can be missed (an outage, a failed delivery), which leaves a row saying "active"
 * after its paid period has ended. That row hides the member's real state: a renewal we never
 * heard about, or a subscription that ended. Stripe is the source of truth, so ask it.
 */
class ReconcileSubscriptions extends Command
{
    protected $signature = 'subscriptions:reconcile
        {--dry-run : List the subscriptions that would be checked without changing anything}
        {--invoices : Also record paid invoices of live subscriptions that have no transaction}
        {--days=40 : How far back --invoices looks}';

    protected $description = 'Refresh Stripe subscriptions whose paid period has ended but still look live';

    /** Statuses that grant access, or may still turn into access. */
    private const OPEN_STATUSES = ['active', 'trialing', 'past_due', 'incomplete'];

    public function handle(StripeService $stripe, BillingWebhookService $billing, SubscriptionNotifier $notifier): int
    {
        $due = Subscription::query()
            ->where('platform', 'stripe')
            ->whereNotNull('provider_subscription_id')
            ->whereIn('status', self::OPEN_STATUSES)
            ->where(function ($query): void {
                $query->where('current_period_end', '<', now())
                    // An abandoned 3D Secure checkout never gets a period end.
                    ->orWhere(fn ($incomplete) => $incomplete->where('status', 'incomplete')->where('created_at', '<', now()->subDay()));
            })
            ->orderBy('id');

        // A Stripe row with no Stripe subscription (added by hand) can never renew.
        $orphans = Subscription::query()
            ->where('platform', 'stripe')
            ->whereNull('provider_subscription_id')
            ->whereIn('status', self::OPEN_STATUSES)
            ->where('current_period_end', '<', now());

        if ($this->option('dry-run')) {
            $this->info((clone $due)->count().' subscription(s) need checking; '.(clone $orphans)->count().' without a Stripe subscription have ended.');

            return self::SUCCESS;
        }

        $expiredOrphans = $orphans->update(['status' => 'expired', 'ends_at' => DB::raw('current_period_end')]);

        // A complimentary plan an admin gave until a date: close it once the date passes and tell the member.
        $expiredGifts = 0;
        Subscription::query()
            ->where('platform', Subscription::PLATFORM_COMPLIMENTARY)
            ->whereIn('status', ['active', 'trialing'])
            ->whereNotNull('current_period_end')
            ->where('current_period_end', '<', now())
            ->with(['plan', 'user'])
            ->lazyById(100)
            ->each(function (Subscription $gift) use ($notifier, &$expiredGifts): void {
                $gift->update(['status' => 'expired', 'ends_at' => $gift->current_period_end]);
                $notifier->ended($gift, Update::ENDED_COMPLIMENTARY_OVER);
                $expiredGifts++;
            });

        $updated = 0;
        $failed = 0;

        $due->lazyById(100)->each(function (Subscription $subscription) use ($stripe, $notifier, &$updated, &$failed): void {
            try {
                $stripeSubscription = $stripe->retrieveSubscription((string) $subscription->provider_subscription_id);
                [$periodStart, $periodEnd] = $stripe->periodDatesFromSubscription($stripeSubscription);

                $previousStatus = $subscription->status;
                $wasCanceling = (bool) $subscription->cancel_at_period_end;

                $subscription->update([
                    'status' => $stripeSubscription->status ?? $subscription->status,
                    'current_period_start' => $periodStart ?? $subscription->current_period_start,
                    'current_period_end' => $periodEnd ?? $subscription->current_period_end,
                    'cancel_at_period_end' => (bool) $stripeSubscription->cancel_at_period_end,
                    'canceled_at' => $this->fromTimestamp($stripeSubscription->canceled_at ?? null) ?? $subscription->canceled_at,
                    'ends_at' => $this->fromTimestamp($stripeSubscription->ended_at ?? null),
                ]);
                $updated++;

                // The customer.subscription.deleted webhook was lost: tell the member now.
                if (in_array($subscription->status, ['canceled', 'incomplete_expired'], true) && $previousStatus !== $subscription->status && $previousStatus !== 'incomplete') {
                    $notifier->ended($subscription, $wasCanceling || $previousStatus === 'active'
                        ? Update::ENDED_PERIOD_OVER
                        : Update::ENDED_PAYMENT_FAILED);
                }
            } catch (InvalidRequestException $e) {
                // Gone from Stripe (deleted, or created in another Stripe account): it cannot bill or renew.
                if ($e->getHttpStatus() === 404) {
                    $subscription->update(['status' => 'expired', 'ends_at' => $subscription->current_period_end ?? now()]);
                    $updated++;

                    return;
                }

                $failed++;
                Log::warning('Subscription reconcile failed.', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);
            } catch (\Throwable $e) {
                $failed++;
                Log::warning('Subscription reconcile failed.', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);
            }
        });

        $this->info("Reconciled {$updated} subscription(s), expired {$expiredOrphans} without a Stripe subscription and {$expiredGifts} complimentary plan(s); {$failed} failed and will be retried next run.");

        if ($this->option('invoices')) {
            $failed += $this->recordMissedInvoices($stripe, $billing, max((int) $this->option('days'), 1));
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * A renewal whose invoice.paid webhook was lost still charged the member: without its
     * transaction it is missing from their billing history and from revenue.
     */
    private function recordMissedInvoices(StripeService $stripe, BillingWebhookService $billing, int $days): int
    {
        $recorded = 0;
        $failed = 0;
        $since = now()->subDays($days);

        Subscription::query()
            ->where('platform', 'stripe')
            ->whereNotNull('provider_subscription_id')
            ->whereIn('status', [...self::OPEN_STATUSES, 'canceled'])
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', $since))
            ->lazyById(100)
            ->each(function (Subscription $subscription) use ($stripe, $billing, $since, &$recorded, &$failed): void {
                try {
                    foreach ($stripe->paidInvoicesForSubscription((string) $subscription->provider_subscription_id, $since) as $invoice) {
                        if (($invoice->amount_paid ?? 0) <= 0 || Transaction::where('provider_invoice_id', $invoice->id)->exists()) {
                            continue;
                        }

                        $billing->handleInvoicePaid($invoice, syncSubscription: false);
                        $recorded++;
                    }
                } catch (\Throwable $e) {
                    $failed++;
                    Log::warning('Invoice backfill failed.', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);
                }
            });

        $this->info("Recorded {$recorded} paid invoice(s) that had no transaction; {$failed} subscription(s) failed.");

        return $failed;
    }

    private function fromTimestamp(mixed $timestamp): ?Carbon
    {
        return is_numeric($timestamp) ? Carbon::createFromTimestamp((int) $timestamp) : null;
    }
}
