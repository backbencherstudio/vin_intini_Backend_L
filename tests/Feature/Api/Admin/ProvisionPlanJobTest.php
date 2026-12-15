<?php

namespace Tests\Feature\Api\Admin;

use App\Jobs\ProvisionPlan;
use App\Models\Plan;
use App\Services\Billing\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Stripe\Price;
use Stripe\Product;
use Tests\TestCase;

class ProvisionPlanJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_job_provisions_stripe_product_and_price(): void
    {
        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createProduct')->once()->andReturn(Product::constructFrom(['id' => 'prod_job']));
            $mock->shouldReceive('createPrice')->once()->andReturn(Price::constructFrom(['id' => 'price_job']));
        });

        $plan = Plan::create([
            'name' => 'Pro',
            'billing_rate' => 9.99,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'features' => ['company_profile'],
        ]);

        ProvisionPlan::dispatchSync($plan);

        $plan->refresh();
        $this->assertSame('prod_job', $plan->stripe_product_id);
        $this->assertSame('price_job', $plan->stripe_price_id);
    }

    public function test_price_in_cents_is_not_a_cent_short(): void
    {
        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createProduct')->once()->andReturn(Product::constructFrom(['id' => 'prod_job']));
            $mock->shouldReceive('createPrice')->once()->with(1999, 'usd', 'month', 'prod_job', Mockery::type('array'))
                ->andReturn(Price::constructFrom(['id' => 'price_job']));
        });

        $plan = Plan::create([
            'name' => 'Pro',
            'billing_rate' => 19.99,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'features' => ['company_profile'],
        ]);

        ProvisionPlan::dispatchSync($plan);
    }

    public function test_job_updates_stripe_product_when_name_changes(): void
    {
        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('updateProduct')
                ->once()
                ->with('prod_x', ['name' => 'New Name'])
                ->andReturn(Product::constructFrom(['id' => 'prod_x']));
        });

        $plan = Plan::create([
            'name' => 'Old Name',
            'billing_rate' => 10.00,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'features' => ['company_profile'],
            'stripe_product_id' => 'prod_x',
            'stripe_price_id' => 'price_x',
        ]);

        ProvisionPlan::dispatchSync($plan, true, ['name' => 'New Name'], false);
    }

    public function test_job_recreates_stripe_price_when_billing_changes(): void
    {
        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('archivePrice')->once()->with('price_x')->andReturn(Price::constructFrom(['id' => 'price_x']));
            $mock->shouldReceive('createPrice')->once()->with(2000, 'usd', 'month', 'prod_x', Mockery::type('array'))->andReturn(Price::constructFrom(['id' => 'price_new']));
        });

        $plan = Plan::create([
            'name' => 'Pro',
            'billing_rate' => 10.00,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'features' => ['company_profile'],
            'stripe_product_id' => 'prod_x',
            'stripe_price_id' => 'price_x',
        ]);

        $plan->update(['billing_rate' => 20.00]);

        ProvisionPlan::dispatchSync($plan, false, [], true);

        $plan->refresh();
        $this->assertSame('price_new', $plan->stripe_price_id);
    }

    public function test_changing_a_price_back_the_same_day_never_reuses_the_archived_price(): void
    {
        $keys = [];

        $this->mock(StripeService::class, function (MockInterface $mock) use (&$keys): void {
            $mock->shouldReceive('archivePrice')->twice()->andReturnUsing(fn (string $id): Price => Price::constructFrom(['id' => $id]));
            $mock->shouldReceive('createPrice')->twice()
                ->andReturnUsing(function (int $amount, string $currency, string $interval, string $product, array $options) use (&$keys): Price {
                    $keys[] = $options['idempotency_key'];

                    return Price::constructFrom(['id' => 'price_'.count($keys)]);
                });
        });

        $plan = Plan::create([
            'name' => 'Pro',
            'billing_rate' => 10.00,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'features' => ['company_profile'],
            'stripe_product_id' => 'prod_x',
            'stripe_price_id' => 'price_original',
        ]);

        // A typo fixed a minute later: $10 -> $100 -> $10.
        $plan->update(['billing_rate' => 100.00]);
        ProvisionPlan::dispatchSync($plan->fresh(), false, [], true);

        $plan->refresh()->update(['billing_rate' => 10.00]);
        ProvisionPlan::dispatchSync($plan->fresh(), false, [], true);

        $this->assertCount(2, array_unique($keys));
        // The $10 price is keyed by the price it replaces, not the $10 key Stripe saw when the plan was first made.
        $this->assertNotSame('price_'.$plan->id.'_1000_monthly', $keys[1]);
        $this->assertSame('price_2', $plan->refresh()->stripe_price_id);
    }
}
