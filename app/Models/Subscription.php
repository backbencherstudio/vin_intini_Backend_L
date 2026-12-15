<?php

namespace App\Models;

use App\Enums\PlanFeature;
use App\Services\Social\VerifiedBadges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Subscription extends Model
{
    /** A plan an admin gave without payment; no store bills it. */
    public const PLATFORM_COMPLIMENTARY = 'complimentary';

    protected $fillable = [
        'user_id',
        'plan_id',
        'platform',
        'provider_subscription_id',
        'provider_customer_id',
        'product_id',
        'price_id',
        'status',
        'current_period_start',
        'current_period_end',
        'cancel_at_period_end',
        'canceled_at',
        'ends_at',
        'store',
        'payment_failed_at',
        'store_grace_ends_at',
        'stripe_event_at',
        'store_event_at',
        'granted_by',
        'grant_note',
    ];

    protected $casts = [
        'current_period_start' => 'datetime',
        'current_period_end' => 'datetime',
        'cancel_at_period_end' => 'boolean',
        'canceled_at' => 'datetime',
        'ends_at' => 'datetime',
        'payment_failed_at' => 'datetime',
        'store_grace_ends_at' => 'datetime',
        'stripe_event_at' => 'datetime',
        'store_event_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // A plan change moves the verified badge, so drop any answer cached for this request.
        $forgetBadge = function (Subscription $subscription): void {
            app(VerifiedBadges::class)->forget($subscription->user_id);
        };
        static::saved($forgetBadge);
        static::deleted($forgetBadge);

        // Start the payment grace clock when a renewal first fails, stop it when the card is paid.
        static::saving(function (Subscription $subscription): void {
            if (! $subscription->isDirty('status')) {
                return;
            }

            if ($subscription->status === 'past_due') {
                $subscription->payment_failed_at ??= now();

                return;
            }

            // The store's grace belongs to that one failed renewal.
            $subscription->store_grace_ends_at = null;

            if (in_array($subscription->status, ['active', 'trialing'], true)) {
                $subscription->payment_failed_at = null;
            }
        });

        // Once the member pays for a plan, a complimentary plan from an admin is no longer needed.
        static::saved(function (Subscription $subscription): void {
            if ($subscription->isComplimentary()
                || ! ($subscription->wasRecentlyCreated || $subscription->wasChanged('status'))
                || ! in_array($subscription->status, ['active', 'trialing'], true)) {
                return;
            }

            static::query()
                ->where('user_id', $subscription->user_id)
                ->where('platform', self::PLATFORM_COMPLIMENTARY)
                ->grantingAccess()
                ->get()
                ->each(fn (Subscription $gift) => $gift->update([
                    'status' => 'canceled',
                    'canceled_at' => now(),
                    'ends_at' => now(),
                ]));
        });
    }

    public static function paymentGraceDays(): int
    {
        return max(0, (int) config('billing.payment_grace_days', 3));
    }

    /**
     * Subscriptions that unlock their plan right now: paid and current, or a renewal that failed
     * less than the grace period ago (the card is still being retried). The plan being switched
     * off for new buyers does not matter: existing members keep it.
     */
    public function scopeGrantingAccess(Builder $query): Builder
    {
        $now = now();

        return $query
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->where(function (Builder $q) use ($now): void {
                $q->where(function (Builder $paid) use ($now): void {
                    $paid->whereIn('status', ['active', 'trialing'])
                        ->where(fn (Builder $p) => $p->whereNull('current_period_end')->orWhere('current_period_end', '>', $now));
                })->orWhere(function (Builder $grace) use ($now): void {
                    $grace->where('status', 'past_due')
                        ->where(function (Builder $window) use ($now): void {
                            $window->where(function (Builder $ours) use ($now): void {
                                $ours->whereNotNull('payment_failed_at')
                                    ->where('payment_failed_at', '>', $now->copy()->subDays(self::paymentGraceDays()));
                            })->orWhere('store_grace_ends_at', '>', $now);
                        });
                });
            });
    }

    /** The same rule as scopeGrantingAccess, for a loaded model. */
    public function grantsAccess(): bool
    {
        if ($this->ends_at !== null && $this->ends_at->isPast()) {
            return false;
        }

        if ($this->status === 'past_due') {
            return $this->graceEndsAt()?->isFuture() ?? false;
        }

        return $this->isActive();
    }

    /**
     * When access ends if the failed payment is not fixed, or null when nothing has failed: our
     * grace days, or the App Store / Google Play grace period when that is longer.
     */
    public function graceEndsAt(): ?Carbon
    {
        if ($this->status !== 'past_due') {
            return null;
        }

        $ours = $this->payment_failed_at?->copy()->addDays(self::paymentGraceDays());
        $store = $this->store_grace_ends_at?->copy();

        if ($ours === null || $store === null) {
            return $ours ?? $store;
        }

        return $store->gt($ours) ? $store : $ours;
    }

    public function isComplimentary(): bool
    {
        return $this->platform === self::PLATFORM_COMPLIMENTARY;
    }

    /** Billed by the App Store or Google Play (through RevenueCat). */
    public function isStoreBilled(): bool
    {
        return $this->platform === 'revenuecat';
    }

    public function isPlayStore(): bool
    {
        return strtoupper((string) $this->store) === 'PLAY_STORE';
    }

    /** The store's name as members know it, or null when the web bills it. */
    public function storeName(): ?string
    {
        if (! $this->isStoreBilled()) {
            return null;
        }

        return $this->isPlayStore() ? 'Google Play' : 'the App Store';
    }

    /** Where the member manages a store subscription: their payment method, auto-renew, cancel. */
    public function storeManagementUrl(): ?string
    {
        if (! $this->isStoreBilled()) {
            return null;
        }

        return $this->isPlayStore()
            ? 'https://play.google.com/store/account/subscriptions'
            : 'https://apps.apple.com/account/subscriptions';
    }

    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function isActive(int $gracePeriodDays = 0): bool
    {
        if (! in_array($this->status, ['active', 'trialing'], true)) {
            return false;
        }

        if ($this->ends_at !== null && $this->ends_at->isPast()) {
            return false;
        }

        if ($this->current_period_end !== null) {
            $threshold = $gracePeriodDays > 0
                ? $this->current_period_end->copy()->addDays($gracePeriodDays)
                : $this->current_period_end;

            if ($threshold->isPast()) {
                return false;
            }
        }

        return true;
    }

    public function allows(PlanFeature $feature): bool
    {
        return in_array($feature->value, $this->plan?->features ?? [], true);
    }

    public function allowsCompanyProfile(): bool
    {
        return $this->allows(PlanFeature::COMPANY_PROFILE);
    }
}
