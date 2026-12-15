<?php

namespace Tests\Feature\Api\Admin;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\RevenueCatService;
use App\Services\Billing\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Stripe\Subscription as StripeSubscription;
use Tests\TestCase;

class SubscriptionManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::create(['name' => 'admin', 'guard_name' => 'api']);
        $this->admin = User::factory()->create(['first_name' => 'Admin', 'last_name' => 'User']);
        $this->admin->assignRole($role);
    }

    public function test_admin_can_list_subscriptions_with_billing_details(): void
    {
        $plan = Plan::create([
            'name' => 'Pro', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles'],
        ]);

        $user = User::factory()->create(['first_name' => 'John', 'last_name' => 'Doe']);

        Subscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_1',
            'status' => 'active',
            'current_period_end' => now()->addDays(10),
        ]);

        $response = $this->actingAs($this->admin, 'api')->getJson('/api/admin/subscriptions');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subscriber.name', 'John Doe')
            ->assertJsonPath('data.0.plan.name', 'Pro')
            ->assertJsonPath('data.0.plan.amount', '9.99')
            ->assertJsonPath('data.0.plan.billing_cycle', 'monthly')
            ->assertJsonPath('data.0.status', 'active')
            ->assertJsonPath('data.0.days_left', 10);
    }

    public function test_admin_can_filter_subscriptions_by_status(): void
    {
        $plan = Plan::create([
            'name' => 'Pro', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles'],
        ]);

        $user = User::factory()->create();

        Subscription::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'platform' => 'stripe',
            'provider_subscription_id' => 'sub_1', 'status' => 'active',
        ]);
        Subscription::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'platform' => 'stripe',
            'provider_subscription_id' => 'sub_2', 'status' => 'canceled',
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('hydrateSubscriptionDates')->zeroOrMoreTimes();
        });

        $response = $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/subscriptions?status=canceled');

        $response
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'canceled')
            ->assertJsonPath('data.0.next_billing_date', null);
    }

    public function test_admin_can_filter_subscriptions_by_date_range(): void
    {
        $plan = Plan::create([
            'name' => 'Pro', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles'],
        ]);

        $user = User::factory()->create();

        $old = Subscription::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'platform' => 'stripe',
            'provider_subscription_id' => 'sub_old', 'status' => 'active',
        ]);
        $old->created_at = now()->subDays(30);
        $old->save();

        $recent = Subscription::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'platform' => 'stripe',
            'provider_subscription_id' => 'sub_recent', 'status' => 'active',
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('hydrateSubscriptionDates')->zeroOrMoreTimes();
        });

        $response = $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/subscriptions?date_from='.now()->subDays(7)->toDateString());

        $response
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $recent->id);

        $response = $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/subscriptions?date_from='.now()->subDays(40)->toDateString().'&date_to='.now()->subDays(10)->toDateString());

        $response
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $old->id);
    }

    public function test_admin_list_hydrates_missing_billing_dates_from_stripe(): void
    {
        // The expected dates are computed from now(); keep it from ticking over a second mid-test.
        $this->freezeSecond();

        $plan = Plan::create([
            'name' => 'Pro', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles'],
        ]);

        $user = User::factory()->create();

        Subscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_live',
            'status' => 'active',
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('hydrateSubscriptionDates')->passthru();
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('retrieveSubscription')->once()->with('sub_live')->andReturn(
                StripeSubscription::constructFrom([
                    'id' => 'sub_live',
                    'status' => 'active',
                    'current_period_start' => now()->timestamp,
                    'current_period_end' => now()->addDays(5)->timestamp,
                    'cancel_at_period_end' => false,
                ]),
            );
        });

        $response = $this->actingAs($this->admin, 'api')->getJson('/api/admin/subscriptions');

        $response
            ->assertOk()
            ->assertJsonPath('data.0.next_billing_date', now()->addDays(5)->toIso8601String())
            ->assertJsonPath('data.0.days_left', 5);

        $this->assertDatabaseHas('subscriptions', [
            'provider_subscription_id' => 'sub_live',
            'status' => 'active',
        ]);
    }

    public function test_admin_list_does_not_ask_stripe_about_ended_subscriptions(): void
    {
        $plan = Plan::create([
            'name' => 'Pro', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles'],
        ]);

        foreach (['canceled', 'expired', 'incomplete_expired'] as $index => $status) {
            Subscription::create([
                'user_id' => User::factory()->create()->id,
                'plan_id' => $plan->id,
                'platform' => 'stripe',
                'provider_subscription_id' => 'sub_ended_'.$index,
                'status' => $status,
                'current_period_end' => now()->subMonths(3),
            ]);
        }

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('hydrateSubscriptionDates')->passthru();
            $mock->shouldReceive('retrieveSubscription')->never();
        });

        $this->actingAs($this->admin, 'api')->getJson('/api/admin/subscriptions')
            ->assertOk()
            ->assertJsonCount(3, 'data');
    }

    public function test_admin_list_computes_next_billing_from_anchor_when_invoice_period_degenerate(): void
    {
        $plan = Plan::create([
            'name' => 'Pro', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles'],
        ]);

        $user = User::factory()->create();

        $anchor = now();

        Subscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_anchor',
            'status' => 'active',
            'current_period_start' => $anchor,
            'current_period_end' => $anchor,
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($anchor): void {
            $mock->shouldReceive('hydrateSubscriptionDates')->passthru();
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('retrieveSubscription')->once()->with('sub_anchor')->andReturn(
                StripeSubscription::constructFrom([
                    'id' => 'sub_anchor',
                    'status' => 'active',
                    'billing_cycle_anchor' => $anchor->timestamp,
                    'cancel_at_period_end' => false,
                    'items' => ['data' => [['price' => ['id' => 'price_1', 'product' => 'prod_1']]]],
                ]),
            );
        });

        $response = $this->actingAs($this->admin, 'api')->getJson('/api/admin/subscriptions');

        $response
            ->assertOk()
            ->assertJsonPath('data.0.next_billing_date', $anchor->copy()->addMonth()->toIso8601String());
    }

    public function test_admin_can_cancel_subscription_at_period_end(): void
    {
        $plan = Plan::create([
            'name' => 'Pro', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles'],
        ]);

        $user = User::factory()->create();

        $subscription = Subscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_1',
            'status' => 'active',
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('cancelSubscription')->once()
                ->with('sub_1', true)
                ->andReturn(StripeSubscription::constructFrom(['id' => 'sub_1', 'cancel_at_period_end' => true]));
        });

        $response = $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/subscriptions/{$subscription->id}/cancel");

        $response
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscription->id,
            'cancel_at_period_end' => true,
            'status' => 'active',
        ]);
    }

    public function test_cancelling_a_past_due_subscription_ends_it_now_so_stripe_stops_retrying(): void
    {
        $subscription = $this->stripeSubscription(['status' => 'past_due', 'provider_subscription_id' => 'sub_x']);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('cancelSubscriptionNow')->once()->with('sub_x')
                ->andReturn(StripeSubscription::constructFrom(['id' => 'sub_x', 'status' => 'canceled']));
            $mock->shouldReceive('cancelSubscription')->never();
        });

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/subscriptions/{$subscription->id}/cancel")
            ->assertOk();

        $subscription->refresh();
        $this->assertSame('canceled', $subscription->status);
        $this->assertNotNull($subscription->ends_at);
    }

    public function test_an_expired_subscription_cannot_be_canceled_again(): void
    {
        $subscription = $this->stripeSubscription(['status' => 'expired']);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('cancelSubscription')->never();
            $mock->shouldReceive('cancelSubscriptionNow')->never();
        });

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/subscriptions/{$subscription->id}/cancel")
            ->assertStatus(422);
    }

    public function test_admin_can_undo_a_scheduled_cancellation(): void
    {
        $subscription = $this->stripeSubscription(['cancel_at_period_end' => true, 'canceled_at' => now(), 'ends_at' => now()->addWeek(), 'provider_subscription_id' => 'sub_x']);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('cancelSubscription')->once()->with('sub_x', false)
                ->andReturn(StripeSubscription::constructFrom(['id' => 'sub_x', 'cancel_at_period_end' => false]));
        });

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/subscriptions/{$subscription->id}/resume")
            ->assertOk();

        $subscription->refresh();
        $this->assertFalse((bool) $subscription->cancel_at_period_end);
        $this->assertNull($subscription->ends_at);
    }

    public function test_a_subscription_that_is_not_canceling_cannot_be_resumed(): void
    {
        $subscription = $this->stripeSubscription();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('cancelSubscription')->never();
        });

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/subscriptions/{$subscription->id}/resume")
            ->assertStatus(422);
    }

    public function test_status_filter_separates_active_from_canceling(): void
    {
        $this->stripeSubscription();
        $canceling = $this->stripeSubscription(['cancel_at_period_end' => true]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('hydrateSubscriptionDates');
        });

        $this->actingAs($this->admin, 'api')->getJson('/api/admin/subscriptions?status=canceling')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $canceling->id);

        $this->actingAs($this->admin, 'api')->getJson('/api/admin/subscriptions?status=active')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_overview_reports_active_members_and_monthly_recurring_revenue(): void
    {
        $yearly = Plan::create(['name' => 'Yearly', 'billing_rate' => 120, 'billing_cycle' => 'yearly', 'status' => 'active', 'features' => ['search_profiles']]);

        $this->stripeSubscription();                                   // 9.99 / month
        $this->stripeSubscription(['plan_id' => $yearly->id]);          // 120 / year = 10 / month
        $this->stripeSubscription(['cancel_at_period_end' => true]);    // active, but will not renew
        $this->stripeSubscription(['status' => 'past_due']);
        $this->stripeSubscription(['status' => 'canceled', 'ends_at' => now()->subMinute()]);

        $this->actingAs($this->admin, 'api')->getJson('/api/admin/subscriptions/overview')
            ->assertOk()
            ->assertJsonPath('data.active', 3)
            ->assertJsonPath('data.canceling', 1)
            ->assertJsonPath('data.past_due', 1)
            ->assertJsonPath('data.ended_this_month', 1)
            ->assertJsonPath('data.mrr', 19.99);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function stripeSubscription(array $attributes = []): Subscription
    {
        $plan = Plan::firstOrCreate(['name' => 'Pro'], [
            'billing_rate' => 9.99, 'billing_cycle' => 'monthly', 'status' => 'active', 'features' => ['search_profiles'],
        ]);

        return Subscription::create(array_merge([
            'user_id' => User::factory()->create()->id,
            'plan_id' => $plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_'.Str::random(10),
            'status' => 'active',
            'current_period_start' => now()->subDays(5),
            'current_period_end' => now()->addDays(25),
        ], $attributes));
    }

    public function test_admin_cannot_cancel_already_canceled_subscription(): void
    {
        $plan = Plan::create([
            'name' => 'Pro', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles'],
        ]);

        $user = User::factory()->create();

        $subscription = Subscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_1',
            'status' => 'canceled',
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('cancelSubscription')->never();
        });

        $response = $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/subscriptions/{$subscription->id}/cancel");

        $response->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_admin_cannot_end_a_store_subscription_that_the_store_keeps_billing(): void
    {
        $plan = Plan::create([
            'name' => 'Pro', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles'],
            'revenuecat_store_identifier_ios' => 'rc_prod_pro',
            'revenuecat_entitlement_identifier' => 'premium',
        ]);

        $user = User::factory()->create();

        $subscription = Subscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'platform' => 'revenuecat',
            'provider_subscription_id' => 'sub_rc_1',
            'provider_customer_id' => (string) $user->id,
            'product_id' => 'rc_prod_pro',
            'status' => 'active',
        ]);

        // RevenueCat cannot cancel or revoke a purchase made in the App Store or Google Play.
        $this->mock(RevenueCatService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('revokeEntitlements');
        });

        $response = $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/subscriptions/{$subscription->id}/cancel");

        $response->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.reason', 'store_managed');

        // Ending access here would leave the member paying the store for nothing.
        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscription->id,
            'status' => 'active',
        ]);
    }
}
