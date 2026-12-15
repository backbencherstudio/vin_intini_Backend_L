<?php

use App\Models\BoostPackage;
use App\Models\Plan;
use Database\Seeders\BoostPackageSeeder;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the plan seeder offers the four approved plans at their prices', function (): void {
    $this->seed(PlanSeeder::class);

    expect(Plan::where('status', 'active')->orderBy('sort_order')->pluck('billing_rate', 'name')->all())->toBe([
        'Premium Monthly' => '4.99',
        'Premium Yearly' => '49.99',
        'Industry Pro Monthly' => '19.99',
        'Industry Pro Yearly' => '199.99',
    ]);
});

test('running the plan seeder on a live database keeps stripe ids and retires old plans', function (): void {
    $old = Plan::create(['name' => 'Pro User', 'billing_rate' => 29.99, 'billing_cycle' => 'monthly', 'status' => 'active', 'features' => []]);
    $existing = Plan::create([
        'name' => 'Premium Monthly',
        'billing_rate' => 4.99,
        'billing_cycle' => 'monthly',
        'status' => 'active',
        'features' => [],
        'stripe_product_id' => 'prod_live',
        'stripe_price_id' => 'price_live',
    ]);

    $this->seed(PlanSeeder::class);
    $this->seed(PlanSeeder::class);

    expect(Plan::count())->toBe(5)
        ->and($old->fresh()->status)->toBe('inactive')
        ->and($existing->fresh()->stripe_price_id)->toBe('price_live')
        ->and($existing->fresh()->features)->toContain('direct_messaging');
});

test('the boost package seeder sets the approved prices', function (): void {
    $this->seed(BoostPackageSeeder::class);

    expect(BoostPackage::orderBy('id')->pluck('price')->map(fn ($price) => (float) $price)->all())->toBe([2.99, 4.99, 5.99])
        ->and(BoostPackage::whereNotNull('estimated_impressions')->exists())->toBeFalse();
});
