<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class Transaction extends Model
{
    /** Payments that brought money in: refunds are subtracted with NET_AMOUNT. */
    public const EARNING_STATUSES = ['succeeded', 'partially_refunded'];

    /** Payments that went through, including any refunded since. */
    public const SUCCESSFUL_STATUSES = ['succeeded', 'partially_refunded', 'refunded'];

    /** Revenue column: what was paid, less what was refunded. */
    public const NET_AMOUNT = 'amount - refunded_amount';

    /** Every revenue figure is in this currency; amounts in any other currency cannot be added to it. */
    public const REPORTING_CURRENCY = 'usd';

    /**
     * Payments that count as revenue, in the reporting currency.
     */
    public function scopeEarning(Builder $query): Builder
    {
        return $query->whereIn($query->qualifyColumn('status'), self::EARNING_STATUSES)
            ->inReportingCurrency();
    }

    public function scopeInReportingCurrency(Builder $query): Builder
    {
        return $query->whereRaw('LOWER('.$query->qualifyColumn('currency').') = ?', [self::REPORTING_CURRENCY]);
    }

    protected $fillable = [
        'provider_transaction_id',
        'checkout_session_id',
        'provider_invoice_id',
        'user_id',
        'plan_id',
        'subscription_id',
        'ad_campaign_id',
        'amount',
        'currency',
        'original_amount',
        'original_currency',
        'card_brand',
        'card_last4',
        'status',
        'refunded_amount',
        'refunded_at',
        'paid_at',
        'period_start',
        'period_end',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'original_amount' => 'decimal:2',
        'refunded_amount' => 'decimal:2',
        'refunded_at' => 'datetime',
        'paid_at' => 'datetime',
        'period_start' => 'datetime',
        'period_end' => 'datetime',
    ];

    /**
     * How far a payment has progressed: a status may only move to the same or a later stage.
     */
    public static function paymentStage(?string $status): int
    {
        return match ($status) {
            'succeeded' => 1,
            'partially_refunded' => 2,
            'refunded' => 3,
            default => 0,
        };
    }

    /**
     * Record a payment by its provider id, or bring the existing row up to date. Our own request
     * and the provider's webhook can record the same payment at the same moment: the unique
     * index lets only one row in, and the other writer then updates that row. A status never
     * moves back to an earlier stage (a late "failed" after "succeeded", "paid" after a refund).
     *
     * @param  array<string, mixed>  $values
     */
    public static function recordForProvider(string $providerTransactionId, array $values): void
    {
        $values['provider_transaction_id'] = $providerTransactionId;

        if (static::updateExisting($providerTransactionId, $values)) {
            return;
        }

        try {
            // A savepoint inside an open transaction, so the duplicate-key error does not end it.
            DB::transaction(fn (): self => static::create($values));
        } catch (UniqueConstraintViolationException) {
            static::updateExisting($providerTransactionId, $values);
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function updateExisting(string $providerTransactionId, array $values): bool
    {
        // A locking read sees the row another writer just committed, even inside our own transaction.
        $existing = static::query()->where('provider_transaction_id', $providerTransactionId)->lockForUpdate()->first();

        if (! $existing instanceof self) {
            return false;
        }

        if (static::paymentStage($values['status'] ?? null) >= static::paymentStage($existing->status)) {
            $existing->update($values);
        }

        return true;
    }

    /**
     * The one invoice number for this payment, the same for the member, the admin and every export.
     */
    public function invoiceNumber(): string
    {
        return sprintf('MU-%06d', $this->id);
    }

    /**
     * Where the money was taken: stripe, app_store, play_store or app_store_other.
     */
    public function paymentPlatform(): string
    {
        $platform = $this->ad_campaign_id !== null
            ? ($this->adCampaign?->payment_platform ?? 'stripe')
            : ($this->subscription?->platform ?? 'stripe');

        if ($platform !== 'revenuecat') {
            return 'stripe';
        }

        return match (strtoupper((string) $this->subscription?->store)) {
            'APP_STORE', 'MAC_APP_STORE' => 'app_store',
            'PLAY_STORE' => 'play_store',
            default => 'app_store_other',
        };
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function adCampaign(): BelongsTo
    {
        return $this->belongsTo(AdCampaign::class);
    }
}
