<?php

declare(strict_types=1);

use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makePublicPlan(array $attributes = []): Plan
{
    return Plan::create(array_merge([
        'name' => 'Premium',
        'short_description' => 'For professionals.',
        'billing_rate' => 10,
        'billing_cycle' => 'monthly',
        'plan_type' => 'premium',
        'status' => 'active',
        'sort_order' => 1,
        'features' => ['direct_messaging', 'job_applications'],
        'stripe_product_id' => 'prod_test',
        'stripe_price_id' => 'price_test',
    ], $attributes));
}

test('visitors see the active web plans without signing in, and no payment identifiers', function (): void {
    makePublicPlan(['name' => 'Industry Pro', 'plan_type' => 'industry', 'sort_order' => 2, 'billing_rate' => 50]);
    makePublicPlan(['discount_percent' => 20, 'discount_duration' => now()->addMonth()->toDateString()]);
    makePublicPlan(['name' => 'Yearly', 'billing_cycle' => 'yearly', 'sort_order' => 3]);
    makePublicPlan(['name' => 'Inactive', 'status' => 'inactive']);
    makePublicPlan(['name' => 'App only', 'stripe_price_id' => null, 'revenuecat_store_identifier_ios' => 'ios.plan']);

    $response = $this->getJson('/api/public/plans')->assertOk();

    expect(collect($response->json('data.plans'))->pluck('name')->all())->toBe(['Premium', 'Industry Pro', 'Yearly']);

    $premium = $response->json('data.plans.0');
    expect($premium['billing_rate'])->toBe('8.00')
        ->and($premium['original_billing_rate'])->toBe('10.00')
        ->and($premium['discount_percent'])->toEqual(20)
        ->and($premium['features'])->toContain(['key' => 'Direct Messaging', 'value' => true])
        ->and($premium['features'])->toContain(['key' => 'Company Profile', 'value' => false])
        ->and(array_keys($premium))->not->toContain('stripe_price_id', 'stripe_product_id', 'revenuecat_store_identifier_ios');

    expect($response->json('data.feature_labels'))->toContain('Direct Messaging', 'Company Profile');
    expect($response->getContent())->not->toContain('price_test')->not->toContain('prod_test');
});

test('an admin change to a plan shows to visitors at once', function (): void {
    $plan = makePublicPlan();

    $this->getJson('/api/public/plans')->assertJsonPath('data.plans.0.billing_rate', '10.00');

    $plan->update(['billing_rate' => 12]);
    $this->getJson('/api/public/plans')->assertJsonPath('data.plans.0.billing_rate', '12.00');

    $plan->update(['status' => 'inactive']);
    $this->getJson('/api/public/plans')->assertJsonCount(0, 'data.plans');
});
