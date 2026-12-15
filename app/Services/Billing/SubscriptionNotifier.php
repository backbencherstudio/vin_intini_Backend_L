<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\AdminBillingAlertNotification;
use App\Notifications\SubscriptionUpdateNotification as Update;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * One place that tells the member (email) and the administrators (dashboard bell) about a
 * subscription change, whichever path made it: our API, a Stripe webhook, a RevenueCat
 * webhook or the reconcile job.
 *
 * The same change can reach us more than once (a webhook retry, or our API call and its own
 * webhook), so each notice is sent once per key. A notice about something that happened long
 * ago (data being repaired after the fact) is not sent at all.
 */
class SubscriptionNotifier
{
    /** How long a sent notice is remembered: longer than Stripe's 3-day webhook retries. */
    private const DEDUPE_DAYS = 45;

    /** Older changes are history being repaired, not news. */
    private const STALE_AFTER_DAYS = 3;

    public function started(Subscription $subscription, ?Transaction $payment = null): void
    {
        if ($this->isStale($payment?->paid_at ?? $subscription->current_period_start ?? $subscription->created_at)) {
            return;
        }

        $this->send("started:{$subscription->id}{$this->term($subscription)}", function () use ($subscription, $payment): void {
            $this->toMember($subscription, new Update(Update::STARTED, $subscription, $payment));
            $this->toAdmins(
                'subscription_started',
                'New subscriber',
                "{$this->who($subscription)} subscribed to {$this->plan($subscription)}{$this->via($subscription)}.",
                $this->overviewUrl($subscription),
                $subscription,
            );
        });
    }

    public function renewed(Subscription $subscription, Transaction $payment): void
    {
        if ($this->isStale($payment->paid_at)) {
            return;
        }

        // Renewals are routine: the member gets a receipt, the admins are not interrupted.
        $this->send("renewed:{$payment->id}", fn () => $this->toMember($subscription, new Update(Update::RENEWED, $subscription, $payment)));
    }

    /**
     * @param  array{store?: string}  $context
     */
    public function cancellationScheduled(Subscription $subscription, string $by, array $context = []): void
    {
        $endsAt = $subscription->ends_at ?? $subscription->current_period_end;

        $this->send("cancel:{$subscription->id}:".($endsAt?->timestamp ?? 0), function () use ($subscription, $by, $endsAt, $context): void {
            $this->toMember($subscription, new Update(Update::CANCELLATION_SCHEDULED, $subscription, null, [...$context, 'by' => $by]));

            // An admin who canceled it already knows.
            if ($by !== Update::BY_ADMIN) {
                $accessEnds = 'Access ends '.($endsAt?->format('M j, Y') ?? 'at the end of the period').'.';

                $this->toAdmins(
                    'subscription_canceled',
                    'Subscription canceled',
                    $by === Update::BY_STORE_SWITCH
                        ? "{$this->who($subscription)} subscribed in ".($context['store'] ?? 'the app').", so their web {$this->plan($subscription)} subscription will not renew. {$accessEnds}"
                        : "{$this->who($subscription)} canceled {$this->plan($subscription)}. {$accessEnds}",
                    $this->overviewUrl($subscription, 'canceling'),
                    $subscription,
                );
            }
        });
    }

    public function resumed(Subscription $subscription, string $by): void
    {
        // Resuming can happen more than once; one notice per period is enough.
        $this->send("resumed:{$subscription->id}:".($subscription->current_period_end?->timestamp ?? 0).':'.now()->format('YmdH'), function () use ($subscription, $by): void {
            Cache::forget($this->key("cancel:{$subscription->id}:".($subscription->current_period_end?->timestamp ?? 0)));
            $this->toMember($subscription, new Update(Update::RESUMED, $subscription, null, ['by' => $by]));

            if ($by !== Update::BY_ADMIN) {
                $this->toAdmins(
                    'subscription_resumed',
                    'Cancellation undone',
                    "{$this->who($subscription)} will keep {$this->plan($subscription)}.",
                    $this->overviewUrl($subscription),
                    $subscription,
                );
            }
        });
    }

    public function paymentFailed(Subscription $subscription, ?string $paymentKey = null): void
    {
        $key = 'failed:'.$subscription->id.':'.($paymentKey ?? ($subscription->current_period_end?->timestamp ?? 0));

        $this->send($key, function () use ($subscription): void {
            $this->toMember($subscription, new Update(Update::PAYMENT_FAILED, $subscription));
            $this->toAdmins(
                'payment_failed',
                'Renewal payment failed',
                "{$this->who($subscription)}'s {$this->plan($subscription)} renewal failed".($subscription->platform === 'stripe' ? '. Stripe is retrying the card.' : '.'),
                $this->overviewUrl($subscription, 'past_due'),
                $subscription,
            );
        });
    }

    /**
     * @param  array{store?: string}  $context
     */
    public function ended(Subscription $subscription, string $reason, array $context = []): void
    {
        if ($this->isStale($subscription->ends_at ?? now())) {
            return;
        }

        $this->send("ended:{$subscription->id}{$this->term($subscription)}", function () use ($subscription, $reason, $context): void {
            $this->toMember($subscription, new Update(Update::ENDED, $subscription, null, [...$context, 'reason' => $reason]));

            if ($reason !== Update::ENDED_BY_ADMIN) {
                $why = match ($reason) {
                    Update::ENDED_PAYMENT_FAILED => 'payment could not be collected',
                    Update::ENDED_REFUNDED => 'payment was refunded',
                    Update::ENDED_COMPLIMENTARY_OVER => 'the complimentary period is over',
                    Update::ENDED_BY_MEMBER_UNPAID => 'the member canceled while a renewal was unpaid',
                    Update::ENDED_REPLACED_BY_STORE => 'the member subscribed in '.($context['store'] ?? 'the app').' while this renewal was unpaid',
                    default => 'it was not renewed',
                };

                $this->toAdmins(
                    'subscription_ended',
                    'Subscription ended',
                    "{$this->who($subscription)}'s {$this->plan($subscription)} ended: {$why}.",
                    $this->overviewUrl($subscription),
                    $subscription,
                );
            }
        });
    }

    /**
     * An admin gave the member a plan without payment. The admins already know: no bell.
     */
    public function complimentaryGranted(Subscription $subscription): void
    {
        $this->send("gift:{$subscription->id}", fn () => $this->toMember($subscription, new Update(Update::COMPLIMENTARY_GRANTED, $subscription)));
    }

    public function refunded(Transaction $payment): void
    {
        $subscription = $payment->subscription;

        if (! $subscription instanceof Subscription) {
            return;
        }

        $cents = (int) round((float) $payment->refunded_amount * 100);

        $this->send("refund:{$payment->id}:{$cents}", function () use ($subscription, $payment): void {
            $this->toMember($subscription, new Update(Update::REFUNDED, $subscription, $payment));
            $this->toAdmins(
                'payment_refunded',
                'Payment refunded',
                '$'.number_format((float) $payment->refunded_amount, 2)." refunded to {$this->who($subscription)} for {$this->plan($subscription)}."
                    .($subscription->status === 'canceled' && $payment->status === 'refunded' ? ' The plan has ended; the member is back on Basic.' : ''),
                '/dashboard/transactions',
                $subscription,
                ['transaction_id' => $payment->id],
            );
        });
    }

    /**
     * A failure here must never undo or block the billing change it reports.
     */
    private function send(string $key, \Closure $deliver): void
    {
        try {
            if (! Cache::add($this->key($key), true, now()->addDays(self::DEDUPE_DAYS))) {
                return;
            }

            $deliver();
        } catch (\Throwable $e) {
            Log::warning('Subscription notification failed.', ['key' => $key, 'error' => $e->getMessage()]);
        }
    }

    private function toMember(Subscription $subscription, Update $notification): void
    {
        $member = $subscription->user;

        if (! $member instanceof User || ! $member->email || $member->trashed()) {
            return;
        }

        $member->notify($notification);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function toAdmins(string $event, string $title, string $body, string $actionUrl, Subscription $subscription, array $details = []): void
    {
        $admins = $this->administrators();

        if ($admins->isEmpty()) {
            return;
        }

        Notification::send($admins, new AdminBillingAlertNotification(
            event: $event,
            title: $title,
            body: $body,
            actionUrl: $actionUrl,
            isHighPriority: false,
            details: [
                'subscription_id' => $subscription->id,
                'subscriber_id' => $subscription->user_id,
                ...$details,
            ],
        ));
    }

    /**
     * @return Collection<int, User>
     */
    private function administrators(): Collection
    {
        return User::query()
            ->whereHas('roles', fn ($query) => $query->where('name', 'admin'))
            ->where('is_suspended', false)
            ->get();
    }

    private function isStale(?Carbon $at): bool
    {
        return $at instanceof Carbon && $at->lt(now()->subDays(self::STALE_AFTER_DAYS));
    }

    private function who(Subscription $subscription): string
    {
        $user = $subscription->user;
        $name = trim(($user?->first_name ?? '').' '.($user?->last_name ?? ''));

        return $name !== '' ? $name : ($user?->email ?? 'A member');
    }

    private function plan(Subscription $subscription): string
    {
        return $subscription->plan?->name ?? 'their plan';
    }

    private function via(Subscription $subscription): string
    {
        if ($subscription->platform !== 'revenuecat') {
            return '';
        }

        return strtoupper((string) $subscription->store) === 'PLAY_STORE' ? ' on Google Play' : ' on the App Store';
    }

    private function overviewUrl(Subscription $subscription, ?string $status = null): string
    {
        $query = array_filter(['search' => $subscription->user?->email, 'status' => $status]);

        return '/dashboard/subscription/overview'.($query ? '?'.http_build_query($query) : '');
    }

    /**
     * A store subscription keeps its row when the member subscribes again after it ended (the
     * store reuses the original transaction id), so each paid term gets its own notices.
     */
    private function term(Subscription $subscription): string
    {
        return $subscription->platform === 'revenuecat'
            ? ':'.($subscription->current_period_start?->timestamp ?? 0)
            : '';
    }

    private function key(string $key): string
    {
        return 'subscription-notice:'.$key;
    }
}
