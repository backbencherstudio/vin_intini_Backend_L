<?php

namespace App\Models;

use App\Enums\PlanType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class Plan extends Model
{
    protected $fillable = [
        'name',
        'short_description',
        'billing_rate',
        'billing_cycle',
        'plan_type',
        'discount_percent',
        'discount_duration',
        'badge_color',
        'status',
        'sort_order',
        'features',
        'stripe_product_id',
        'stripe_price_id',
        'revenuecat_store_identifier_ios',
        'revenuecat_store_identifier_android',
        'revenuecat_entitlement_identifier',
    ];

    protected $attributes = [
        'status' => 'active',
        'plan_type' => 'premium',
    ];

    /** Cache key of the plans shown to visitors (`GET /api/public/plans`). */
    public const PUBLIC_CACHE_KEY = 'public_plans:v1';

    protected static function booted(): void
    {
        // An admin edit shows on the home page at once, not after the cache runs out.
        static::saved(fn () => Cache::forget(self::PUBLIC_CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::PUBLIC_CACHE_KEY));
    }

    protected function casts(): array
    {
        return [
            'features' => 'array',
            'billing_rate' => 'decimal:2',
            'discount_percent' => 'decimal:2',
            'discount_duration' => 'date',
            'plan_type' => PlanType::class,
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function isRevenueCat(): bool
    {
        return ! is_null($this->revenuecat_store_identifier_ios)
            || ! is_null($this->revenuecat_store_identifier_android);
    }

    public function hasActiveDiscount(): bool
    {
        $discount = (float) ($this->discount_percent ?? 0);

        if ($discount <= 0 || $discount >= 100) {
            return false;
        }

        if ($this->discount_duration && $this->discount_duration->copy()->endOfDay()->isPast()) {
            return false;
        }

        return true;
    }

    public function effectiveBillingRate(): string
    {
        $base = (float) ($this->billing_rate ?? 0);

        if (! $this->hasActiveDiscount()) {
            return number_format($base, 2, '.', '');
        }

        $discount = (float) $this->discount_percent;
        $discounted = max(0, round($base * (1 - ($discount / 100)), 2));

        return number_format($discounted, 2, '.', '');
    }
}
