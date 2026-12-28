<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\PlanFeature;
use App\Http\Controllers\Controller;
use App\Models\Plan;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * The membership plans for visitors who are not signed in (the home page's Plans & Pricing).
 * Only plans that can be bought on the website are listed, and only what a visitor needs to
 * compare them: no Stripe or store identifiers.
 */
class PublicPlanController extends Controller
{
    public function index(): JsonResponse
    {
        $plans = Cache::remember(Plan::PUBLIC_CACHE_KEY, now()->addMinutes(5), fn (): array => Plan::query()
            ->where('status', 'active')
            ->whereNotNull('stripe_price_id')
            ->orderBy('sort_order')
            ->orderBy('billing_rate')
            ->get()
            ->map(function (Plan $plan): array {
                $hasDiscount = $plan->hasActiveDiscount();

                return [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'short_description' => $plan->short_description,
                    'plan_type' => $plan->plan_type,
                    'billing_cycle' => $plan->billing_cycle,
                    'billing_rate' => $plan->effectiveBillingRate(),
                    'original_billing_rate' => number_format((float) $plan->billing_rate, 2, '.', ''),
                    'discount_percent' => $hasDiscount ? (float) $plan->discount_percent : 0,
                    'badge_color' => $plan->badge_color,
                    'features' => PlanFeature::listFor($plan->features ?? []),
                ];
            })
            ->all());

        return response()->json([
            'success' => true,
            'data' => [
                'plans' => $plans,
                // Labels in order, so the page can draw the free Basic column without a paid plan.
                'feature_labels' => array_values(PlanFeature::labels()),
            ],
        ]);
    }
}
