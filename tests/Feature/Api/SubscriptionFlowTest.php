<?php

namespace Tests\Feature\Api;

use App\Enums\OtpType;
use App\Models\AdCampaign;
use App\Models\BoostPackage;
use App\Models\Industry;
use App\Models\IndustryCategory;
use App\Models\IndustryProduct;
use App\Models\IndustrySections;
use App\Models\Otp;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserProfile;
use App\Notifications\SubscriptionOtpNotification;
use App\Services\Billing\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Stripe\Customer;
use Stripe\Exception\ApiConnectionException;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;
use Stripe\Subscription as StripeSubscription;
use Tests\TestCase;

class SubscriptionFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

        $this->user = User::factory()->create([
            'is_verified' => true,
            'first_name' => 'John',
            'last_name' => 'Doe',
        ]);
        $this->user->assignRole($role);
        UserProfile::create(['user_id' => $this->user->id]);
    }

    private function makePlan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'name' => 'Pro',
            'billing_rate' => 9.99,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'features' => ['search_profiles', 'unlimited_direct_messaging'],
            'stripe_product_id' => 'prod_1',
            'stripe_price_id' => 'price_1',
        ], $overrides));
    }

    private function seedSubscriptionOtp(string $otp = '1234', ?Carbon $expiresAt = null): Otp
    {
        return Otp::create([
            'user_id' => $this->user->id,
            'type' => OtpType::SUBSCRIPTION->value,
            'otp' => $otp,
            'expires_at' => $expiresAt ?? now()->addMinutes(2),
        ]);
    }

    private function fakeStripeSubscription(array $overrides = []): StripeSubscription
    {
        return StripeSubscription::constructFrom(array_merge([
            'id' => 'sub_mock',
            'status' => 'active',
            'customer' => 'cus_mock',
            'cancel_at_period_end' => false,
            'items' => [
                'data' => [
                    ['price' => ['id' => 'price_1', 'product' => 'prod_1']],
                ],
            ],
            'latest_invoice' => [
                'payment_intent' => [
                    'id' => 'pi_mock',
                    'client_secret' => 'pi_mock_secret_123',
                    'status' => 'succeeded',
                    'amount' => 999,
                    'currency' => 'usd',
                    'payment_method' => ['card' => ['brand' => 'visa', 'last4' => '4242']],
                ],
            ],
        ], $overrides));
    }

    public function test_user_can_fetch_only_active_plans_with_stripe_price(): void
    {
        Plan::create([
            'name' => 'Free', 'billing_rate' => 0, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles'],
        ]);
        Plan::create([
            'name' => 'Pro', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles', 'unlimited_direct_messaging'],
            'stripe_product_id' => 'prod_1', 'stripe_price_id' => 'price_1',
        ]);
        Plan::create([
            'name' => 'NoStripe', 'billing_rate' => 5, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles'],
        ]);
        Plan::create([
            'name' => 'Hidden', 'billing_rate' => 5, 'billing_cycle' => 'monthly',
            'status' => 'inactive', 'features' => ['search_profiles'],
        ]);

        $response = $this->actingAs($this->user, 'api')->getJson('/api/plans');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.stripe_public_key', config('services.stripe.key'))
            ->assertJsonCount(1, 'data.plans')
            ->assertJsonPath('data.plans.0.name', 'Pro')
            ->assertJsonPath('data.plans.0.stripe_price_id', 'price_1');
    }

    public function test_plans_returns_revenuecat_checkout_type_for_rc_plans(): void
    {
        Plan::create([
            'name' => 'RC Pro', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles'],
            'revenuecat_store_identifier_ios' => 'rc_prod', 'revenuecat_entitlement_identifier' => 'premium',
        ]);

        $response = $this->actingAs($this->user, 'api')->getJson('/api/plans');

        $response->assertOk();

        $plans = collect($response->json('data.plans'));
        $this->assertContains('RC Pro', $plans->pluck('name')->all());

        $rcPlan = $plans->firstWhere('name', 'RC Pro');
        $this->assertSame('revenuecat', $rcPlan['checkout_type']);
    }

    public function test_plans_filter_by_billing_cycle(): void
    {
        Plan::create([
            'name' => 'Pro Monthly', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles'],
            'stripe_product_id' => 'prod_1', 'stripe_price_id' => 'price_1',
        ]);
        Plan::create([
            'name' => 'Pro Yearly', 'billing_rate' => 99.99, 'billing_cycle' => 'yearly',
            'status' => 'active', 'features' => ['search_profiles'],
            'stripe_product_id' => 'prod_2', 'stripe_price_id' => 'price_2',
        ]);

        $response = $this->actingAs($this->user, 'api')->getJson('/api/plans?billing_cycle=monthly');

        $response
            ->assertOk()
            ->assertJsonCount(1, 'data.plans')
            ->assertJsonPath('data.plans.0.name', 'Pro Monthly');
    }

    public function test_plans_filter_by_plan_type(): void
    {
        Plan::create([
            'name' => 'Premium Plan', 'billing_rate' => 19.99, 'billing_cycle' => 'monthly',
            'plan_type' => 'premium', 'status' => 'active', 'features' => ['search_profiles'],
            'stripe_product_id' => 'prod_1', 'stripe_price_id' => 'price_1',
        ]);
        Plan::create([
            'name' => 'Industry Plan', 'billing_rate' => 49.99, 'billing_cycle' => 'monthly',
            'plan_type' => 'industry', 'status' => 'active', 'features' => ['search_profiles'],
            'stripe_product_id' => 'prod_2', 'stripe_price_id' => 'price_2',
        ]);

        $response = $this->actingAs($this->user, 'api')->getJson('/api/plans?plan_type=industry');

        $response
            ->assertOk()
            ->assertJsonCount(1, 'data.plans')
            ->assertJsonPath('data.plans.0.name', 'Industry Plan');

        $responseFallbackParam = $this->actingAs($this->user, 'api')->getJson('/api/plans?type=premium');

        $responseFallbackParam
            ->assertOk()
            ->assertJsonCount(1, 'data.plans')
            ->assertJsonPath('data.plans.0.name', 'Premium Plan');
    }

    public function test_plans_return_all_cycles_when_billing_cycle_not_provided(): void
    {
        Plan::create([
            'name' => 'Pro Monthly', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles'],
            'stripe_product_id' => 'prod_1', 'stripe_price_id' => 'price_1',
        ]);
        Plan::create([
            'name' => 'Pro Yearly', 'billing_rate' => 99.99, 'billing_cycle' => 'yearly',
            'status' => 'active', 'features' => ['search_profiles'],
            'stripe_product_id' => 'prod_2', 'stripe_price_id' => 'price_2',
        ]);

        $response = $this->actingAs($this->user, 'api')->getJson('/api/plans');

        $response
            ->assertOk()
            ->assertJsonCount(2, 'data.plans')
            ->assertJsonPath('data.plans.0.name', 'Pro Monthly')
            ->assertJsonPath('data.plans.1.name', 'Pro Yearly');
    }

    public function test_plans_returns_features_as_boolean_map(): void
    {
        Plan::create([
            'name' => 'Pro', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active',
            'features' => ['company_profile', 'direct_messaging'],
            'stripe_product_id' => 'prod_1', 'stripe_price_id' => 'price_1',
        ]);

        $response = $this->actingAs($this->user, 'api')->getJson('/api/plans');

        $response
            ->assertOk()
            ->assertJsonPath('data.plans.0.features', [
                ['key' => 'Company Profile', 'value' => true],
                ['key' => 'Build Your Network', 'value' => false],
                ['key' => 'Join Collaboration Groups', 'value' => false],
                ['key' => 'Direct messaging with connections', 'value' => true],
                ['key' => 'Direct messaging with all platform users', 'value' => true],
                ['key' => 'Posts, Articles, Photos, Videos', 'value' => false],
                ['key' => 'See Who Viewed Your Profile', 'value' => false],
                ['key' => 'Job Applications (Submit CV/Resume)', 'value' => false],
                ['key' => 'Job Applications (Receive CV/Resume)', 'value' => false],
                ['key' => 'Connect with Organizations', 'value' => false],
                ['key' => 'Product Advertisement', 'value' => false],
            ]);
    }

    public function test_send_otp_rejects_revenuecat_checkout_type(): void
    {
        $plan = $this->makePlan();

        $response = $this->actingAs($this->user, 'api')
            ->postJson('/api/subscriptions/send-otp', [
                'plan_id' => $plan->id,
                'checkout_type' => 'revenuecat',
            ]);

        $response->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_send_otp_rejects_stripe_plan_without_stripe_price(): void
    {
        $plan = $this->makePlan([
            'stripe_price_id' => null,
        ]);

        $response = $this->actingAs($this->user, 'api')
            ->postJson('/api/subscriptions/send-otp', [
                'plan_id' => $plan->id,
                'checkout_type' => 'stripe',
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'This plan is not configured for Stripe payments.');
    }

    public function test_send_otp_requires_checkout_type(): void
    {
        $plan = $this->makePlan();

        $response = $this->actingAs($this->user, 'api')
            ->postJson('/api/subscriptions/send-otp', ['plan_id' => $plan->id]);

        $response->assertStatus(422);
    }

    public function test_user_can_cancel_own_stripe_subscription(): void
    {
        $plan = $this->makePlan();
        $subscription = Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_mock',
            'status' => 'active',
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('cancelSubscription')
                ->once()
                ->with('sub_mock', true)
                ->andReturn(StripeSubscription::constructFrom([
                    'id' => 'sub_mock', 'status' => 'active', 'cancel_at_period_end' => true,
                ]));
        });

        $response = $this->actingAs($this->user, 'api')
            ->postJson("/api/subscriptions/{$subscription->id}/cancel");

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.subscription.cancel_at_period_end', true);

        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscription->id,
            'cancel_at_period_end' => true,
            'status' => 'active',
        ]);
    }

    public function test_send_otp_sends_otp_and_requires_verification(): void
    {
        Notification::fake();

        $plan = $this->makePlan();

        $response = $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/send-otp', [
            'plan_id' => $plan->id,
            'checkout_type' => 'stripe',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.requires_verification', true)
            ->assertJsonPath('data.email', $this->user->email);

        Notification::assertSentTo($this->user, SubscriptionOtpNotification::class);

        $this->assertDatabaseHas('otps', [
            'user_id' => $this->user->id,
            'type' => OtpType::SUBSCRIPTION->value,
        ]);
        $otpRecord = Otp::where('user_id', $this->user->id)
            ->where('type', OtpType::SUBSCRIPTION->value)
            ->first();
        $this->assertNotNull($otpRecord);
        $this->assertTrue($otpRecord->expires_at->greaterThan(now()));
        $this->assertDatabaseMissing('subscriptions', ['user_id' => $this->user->id]);
    }

    public function test_going_back_to_checkout_reuses_the_code_already_sent(): void
    {
        Notification::fake();
        $plan = $this->makePlan();
        $this->seedSubscriptionOtp('4321');

        $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/send-otp', [
            'plan_id' => $plan->id,
            'checkout_type' => 'stripe',
        ])
            ->assertOk()
            ->assertJsonPath('data.already_sent', true);

        Notification::assertNothingSent();
        $this->assertSame('4321', (string) Otp::where('user_id', $this->user->id)->value('otp'));
    }

    public function test_a_new_code_can_be_requested_once_a_minute(): void
    {
        Notification::fake();
        $plan = $this->makePlan();
        $this->seedSubscriptionOtp('4321');
        $request = ['plan_id' => $plan->id, 'checkout_type' => 'stripe', 'resend' => true];

        $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/send-otp', $request)
            ->assertStatus(429)
            ->assertJsonPath('success', false);
        Notification::assertNothingSent();

        $this->travel(61)->seconds();

        $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/send-otp', $request)
            ->assertOk()
            ->assertJsonPath('data.already_sent', false);
        Notification::assertSentTo($this->user, SubscriptionOtpNotification::class);
        $this->assertNotSame('4321', (string) Otp::where('user_id', $this->user->id)->value('otp'));
    }

    public function test_a_declined_card_shows_the_bank_reason_and_keeps_the_code(): void
    {
        $plan = $this->makePlan();
        $this->seedSubscriptionOtp();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getOrCreateCustomer')->once()->andReturn(Customer::constructFrom(['id' => 'cus_mock']));
            $mock->shouldReceive('endUnpaidSubscriptions')->once()->andReturn([]);
            $mock->shouldReceive('liveSubscriptionIds')->once()->andReturn([]);
            $mock->shouldReceive('attachPaymentMethod')->once()->andReturn(PaymentMethod::constructFrom(['id' => 'pm_mock']));
            $mock->shouldReceive('createSubscription')->once()->andReturn($this->fakeStripeSubscription([
                'status' => 'incomplete',
                'latest_invoice' => [
                    'payment_intent' => [
                        'id' => 'pi_declined',
                        'status' => 'requires_payment_method',
                        'amount' => 999,
                        'currency' => 'usd',
                        'last_payment_error' => ['message' => 'Your card has insufficient funds.'],
                    ],
                ],
            ]));
            // The unpaid subscription Stripe created is ended, not left to linger.
            $mock->shouldReceive('cancelSubscriptionNow')->once()->with('sub_mock');
        });

        $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', [
            'plan_id' => $plan->id,
            'otp' => '1234',
            'payment_method' => 'pm_mock',
            'checkout_type' => 'stripe',
        ])
            ->assertStatus(422)
            ->assertJsonPath('data.reason', 'card_declined')
            ->assertJsonPath('message', 'Your card has insufficient funds.');

        $this->assertDatabaseMissing('subscriptions', ['user_id' => $this->user->id]);
        $this->assertDatabaseHas('otps', ['user_id' => $this->user->id, 'type' => OtpType::SUBSCRIPTION->value]);
    }

    public function test_create_without_otp_returns_validation_error(): void
    {
        $plan = $this->makePlan();

        $response = $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', [
            'plan_id' => $plan->id,
            'checkout_type' => 'stripe',
        ]);

        $response->assertStatus(422);
    }

    public function test_create_with_invalid_otp_returns_400(): void
    {
        $plan = $this->makePlan();

        $this->seedSubscriptionOtp();

        $response = $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', [
            'plan_id' => $plan->id,
            'otp' => '9999',
            'payment_method' => 'pm_mock',
            'checkout_type' => 'stripe',
        ]);

        $response->assertStatus(400)->assertJsonPath('success', false);
    }

    public function test_create_with_expired_otp_returns_400_and_can_resend(): void
    {
        $plan = $this->makePlan();

        $this->seedSubscriptionOtp(expiresAt: now()->subMinute());

        $response = $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', [
            'plan_id' => $plan->id,
            'otp' => '1234',
            'payment_method' => 'pm_mock',
            'checkout_type' => 'stripe',
        ]);

        $response
            ->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.can_resend_otp', true);
    }

    public function test_create_with_valid_otp_creates_subscription_and_transaction(): void
    {
        $plan = $this->makePlan();

        $this->seedSubscriptionOtp();

        $this->mock(StripeService::class, function (MockInterface $mock) use ($plan): void {
            $mock->shouldReceive('getOrCreateCustomer')->once()->andReturn(
                Customer::constructFrom(['id' => 'cus_mock']),
            );
            $mock->shouldReceive('endUnpaidSubscriptions')->once()->andReturn([]);
            $mock->shouldReceive('liveSubscriptionIds')->once()->with('cus_mock')->andReturn([]);
            $mock->shouldReceive('attachPaymentMethod')->once()
                ->with('pm_mock', 'cus_mock')
                ->andReturn(PaymentMethod::constructFrom(['id' => 'pm_mock']));
            $mock->shouldReceive('createSubscription')->once()
                ->withArgs(fn ($planArg, $customerId, $userId, $pmId): bool => $planArg->is($plan) && $customerId === 'cus_mock' && $pmId === 'pm_mock')
                ->andReturn($this->fakeStripeSubscription());
            $mock->shouldReceive('periodDatesFromSubscription')->once()
                ->andReturn([now()->subMonth(), now()->addMonth()]);
        });

        $response = $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', [
            'plan_id' => $plan->id,
            'otp' => '1234',
            'payment_method' => 'pm_mock',
            'checkout_type' => 'stripe',
        ]);

        $response
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.subscription.status', 'active')
            ->assertJsonPath('data.subscription.plan.name', 'Pro');

        $this->assertDatabaseHas('subscriptions', [
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'provider_subscription_id' => 'sub_mock',
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('transactions', [
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'provider_transaction_id' => 'pi_mock',
            'status' => 'succeeded',
            'amount' => 9.99,
            'card_brand' => 'visa',
            'card_last4' => '4242',
        ]);

        $this->assertDatabaseMissing('otps', [
            'user_id' => $this->user->id,
            'type' => OtpType::SUBSCRIPTION->value,
        ]);
    }

    public function test_create_returns_client_secret_when_payment_requires_action(): void
    {
        $plan = $this->makePlan();

        $this->seedSubscriptionOtp();

        $this->mock(StripeService::class, function (MockInterface $mock) use ($plan): void {
            $mock->shouldReceive('getOrCreateCustomer')->once()->andReturn(
                Customer::constructFrom(['id' => 'cus_mock']),
            );
            $mock->shouldReceive('endUnpaidSubscriptions')->once()->andReturn([]);
            $mock->shouldReceive('liveSubscriptionIds')->once()->with('cus_mock')->andReturn([]);
            $mock->shouldReceive('attachPaymentMethod')->once()
                ->with('pm_mock', 'cus_mock')
                ->andReturn(PaymentMethod::constructFrom(['id' => 'pm_mock']));
            $mock->shouldReceive('createSubscription')->once()
                ->withArgs(fn ($planArg, $customerId, $userId, $pmId): bool => $planArg->is($plan) && $customerId === 'cus_mock' && $pmId === 'pm_mock')
                ->andReturn($this->fakeStripeSubscription([
                    'id' => 'sub_3ds',
                    'status' => 'incomplete',
                    'latest_invoice' => [
                        'payment_intent' => [
                            'id' => 'pi_3ds',
                            'client_secret' => 'pi_3ds_secret_xyz',
                            'status' => 'requires_action',
                            'amount' => 999,
                            'currency' => 'usd',
                        ],
                    ],
                ]));
            $mock->shouldReceive('periodDatesFromSubscription')->once()
                ->andReturn([now()->subMonth(), now()->addMonth()]);
        });

        $response = $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', [
            'plan_id' => $plan->id,
            'otp' => '1234',
            'payment_method' => 'pm_mock',
            'checkout_type' => 'stripe',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.payment_intent_client_secret', 'pi_3ds_secret_xyz')
            ->assertJsonPath('data.payment_status', 'requires_action');

        $this->assertDatabaseHas('subscriptions', [
            'user_id' => $this->user->id,
            'provider_subscription_id' => 'sub_3ds',
            'status' => 'incomplete',
        ]);
    }

    public function test_create_returns_client_secret_with_current_stripe_invoice_shape(): void
    {
        $plan = $this->makePlan();

        $this->seedSubscriptionOtp();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getOrCreateCustomer')->once()->andReturn(Customer::constructFrom(['id' => 'cus_mock']));
            $mock->shouldReceive('endUnpaidSubscriptions')->once()->andReturn([]);
            $mock->shouldReceive('liveSubscriptionIds')->once()->andReturn([]);
            $mock->shouldReceive('attachPaymentMethod')->once()->andReturn(PaymentMethod::constructFrom(['id' => 'pm_mock']));
            $mock->shouldReceive('createSubscription')->once()->andReturn($this->fakeStripeSubscription([
                'id' => 'sub_3ds_new',
                'status' => 'incomplete',
                'latest_invoice' => [
                    'payments' => ['data' => [['payment' => ['payment_intent' => 'pi_new']]]],
                    'confirmation_secret' => ['client_secret' => 'pi_new_secret_abc'],
                ],
            ]));
            $mock->shouldReceive('retrievePaymentIntent')->once()->with('pi_new')->andReturn(PaymentIntent::constructFrom([
                'id' => 'pi_new',
                'client_secret' => 'pi_new_secret_abc',
                'status' => 'requires_action',
                'amount' => 999,
                'currency' => 'usd',
            ]));
            $mock->shouldReceive('periodDatesFromSubscription')->andReturn([now(), now()->addMonth()]);
        });

        $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', [
            'plan_id' => $plan->id,
            'otp' => '1234',
            'payment_method' => 'pm_mock',
            'checkout_type' => 'stripe',
        ])
            ->assertOk()
            ->assertJsonPath('data.requires_action', true)
            ->assertJsonPath('data.payment_intent_client_secret', 'pi_new_secret_abc');
    }

    public function test_create_is_refused_when_stripe_already_bills_the_user(): void
    {
        $plan = $this->makePlan();

        $this->seedSubscriptionOtp();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getOrCreateCustomer')->once()->andReturn(Customer::constructFrom(['id' => 'cus_mock']));
            $mock->shouldReceive('endUnpaidSubscriptions')->once()->andReturn([]);
            $mock->shouldReceive('liveSubscriptionIds')->once()->andReturn(['sub_existing']);
            $mock->shouldReceive('createSubscription')->never();
        });

        $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', [
            'plan_id' => $plan->id,
            'otp' => '1234',
            'payment_method' => 'pm_mock',
            'checkout_type' => 'stripe',
        ])->assertStatus(422);

        $this->assertDatabaseCount('subscriptions', 0);
    }

    public function test_create_is_refused_while_another_payment_is_in_progress(): void
    {
        $plan = $this->makePlan();

        $this->seedSubscriptionOtp();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createSubscription')->never();
        });

        $lock = Cache::lock('subscription-create:'.$this->user->id, 60);
        $lock->get();

        try {
            $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', [
                'plan_id' => $plan->id,
                'otp' => '1234',
                'payment_method' => 'pm_mock',
                'checkout_type' => 'stripe',
            ])->assertStatus(429);
        } finally {
            $lock->release();
        }
    }

    public function test_too_many_wrong_codes_lock_the_otp(): void
    {
        $plan = $this->makePlan();

        $this->seedSubscriptionOtp();

        $payload = [
            'plan_id' => $plan->id,
            'otp' => '9999',
            'payment_method' => 'pm_mock',
            'checkout_type' => 'stripe',
        ];

        for ($attempt = 1; $attempt < 5; $attempt++) {
            $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', $payload)->assertStatus(400);
        }

        $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', $payload)
            ->assertStatus(429)
            ->assertJsonPath('data.can_resend_otp', true);

        $this->assertDatabaseMissing('otps', ['user_id' => $this->user->id, 'type' => OtpType::SUBSCRIPTION->value]);

        // Even the right code no longer works: a new one must be requested.
        $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', [...$payload, 'otp' => '1234'])
            ->assertStatus(400);
    }

    public function test_user_cannot_create_subscription_when_already_active(): void
    {
        $plan = $this->makePlan();

        Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_active',
            'status' => 'active',
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getOrCreateCustomer')->never();
            $mock->shouldReceive('attachPaymentMethod')->never();
            $mock->shouldReceive('createSubscription')->never();
        });

        $response = $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/send-otp', [
            'plan_id' => $plan->id,
            'checkout_type' => 'stripe',
        ]);

        $response->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_create_returns_422_when_stripe_fails_and_rolls_back(): void
    {
        $plan = $this->makePlan();

        $this->seedSubscriptionOtp();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getOrCreateCustomer')->once()->andThrow(
                new ApiConnectionException('Stripe is down'),
            );
            $mock->shouldReceive('attachPaymentMethod')->never();
            $mock->shouldReceive('createSubscription')->never();
        });

        $response = $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', [
            'plan_id' => $plan->id,
            'otp' => '1234',
            'payment_method' => 'pm_mock',
            'checkout_type' => 'stripe',
        ]);

        $response
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'We could not complete the payment with this card. Please try a different card.');

        $this->assertDatabaseMissing('subscriptions', ['user_id' => $this->user->id]);
        $this->assertDatabaseMissing('transactions', ['user_id' => $this->user->id]);
    }

    public function test_user_cannot_subscribe_to_inactive_plan(): void
    {
        $plan = Plan::create([
            'name' => 'Old', 'billing_rate' => 5, 'billing_cycle' => 'monthly',
            'status' => 'inactive', 'features' => ['search_profiles'],
            'stripe_price_id' => 'price_1',
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getOrCreateCustomer')->never();
            $mock->shouldReceive('attachPaymentMethod')->never();
            $mock->shouldReceive('createSubscription')->never();
        });

        $this->seedSubscriptionOtp();

        $response = $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', [
            'plan_id' => $plan->id,
            'otp' => '1234',
            'payment_method' => 'pm_mock',
            'checkout_type' => 'stripe',
        ]);

        $response->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_create_rejects_revenuecat_checkout_type(): void
    {
        $plan = $this->makePlan();

        $this->seedSubscriptionOtp();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getOrCreateCustomer')->never();
            $mock->shouldReceive('attachPaymentMethod')->never();
            $mock->shouldReceive('createSubscription')->never();
        });

        $response = $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', [
            'plan_id' => $plan->id,
            'otp' => '1234',
            'payment_method' => 'pm_mock',
            'checkout_type' => 'revenuecat',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'This plan is purchased in the app store via RevenueCat. Complete the purchase in the app and your subscription will activate automatically.');
    }

    public function test_create_requires_checkout_type(): void
    {
        $plan = $this->makePlan();

        $response = $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', [
            'plan_id' => $plan->id,
            'otp' => '1234',
            'payment_method' => 'pm_mock',
        ]);

        $response->assertStatus(422);
    }

    public function test_create_rejects_stripe_plan_without_stripe_price(): void
    {
        $plan = $this->makePlan(['stripe_price_id' => null]);

        $this->seedSubscriptionOtp();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getOrCreateCustomer')->never();
            $mock->shouldReceive('attachPaymentMethod')->never();
            $mock->shouldReceive('createSubscription')->never();
        });

        $response = $this->actingAs($this->user, 'api')->postJson('/api/subscriptions/create', [
            'plan_id' => $plan->id,
            'otp' => '1234',
            'payment_method' => 'pm_mock',
            'checkout_type' => 'stripe',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'This plan is not configured for Stripe payments.');
    }

    public function test_status_returns_inactive_when_no_subscription(): void
    {
        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/subscriptions/status');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.isActive', false)
            ->assertJsonPath('data.plan', null);
    }

    public function test_status_returns_plan_and_expiry_for_active_subscription(): void
    {
        $plan = Plan::create([
            'name' => 'Pro', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles', 'unlimited_direct_messaging'],
        ]);

        Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_1',
            'status' => 'active',
            'current_period_end' => now()->addDays(20),
        ]);

        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/subscriptions/status');

        $response
            ->assertOk()
            ->assertJsonPath('data.isActive', true)
            ->assertJsonPath('data.plan.id', $plan->id)
            ->assertJsonPath('data.plan.name', 'Pro')
            ->assertJsonPath('data.plan.features.0', 'search_profiles')
            ->assertJsonPath('data.willRenew', true);
    }

    public function test_status_picks_up_a_finished_3d_secure_payment_from_stripe(): void
    {
        $plan = $this->makePlan();

        $subscription = Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_3ds',
            'status' => 'incomplete',
            'current_period_end' => now()->addMonth(),
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('hydrateSubscriptionDates')->passthru();
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('retrieveSubscription')->once()->with('sub_3ds')->andReturn(StripeSubscription::constructFrom([
                'id' => 'sub_3ds',
                'status' => 'active',
                'cancel_at_period_end' => false,
                'items' => ['data' => [['current_period_start' => now()->timestamp, 'current_period_end' => now()->addMonth()->timestamp]]],
            ]));
        });

        $this->actingAs($this->user, 'api')->getJson('/api/subscriptions/status')
            ->assertOk()
            ->assertJsonPath('data.isActive', true);

        $this->assertSame('active', $subscription->fresh()->status);
    }

    public function test_me_returns_free_user_when_no_subscription(): void
    {
        $response = $this->actingAs($this->user, 'api')->getJson('/api/me');

        $response
            ->assertOk()
            ->assertJsonPath('subscription.is_subscribed', false)
            ->assertJsonPath('subscription.plan_name', null)
            ->assertJsonPath('subscription.plan_type', null)
            ->assertJsonPath('subscription.expires_at', null)
            ->assertJsonPath('subscription.will_renew', null);
    }

    public function test_me_returns_plan_name_for_active_subscription(): void
    {
        $plan = Plan::create([
            'name' => 'Premium', 'billing_rate' => 19.99, 'billing_cycle' => 'yearly',
            'status' => 'active', 'features' => ['search_profiles', 'unlimited_direct_messaging'],
        ]);

        Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_1',
            'status' => 'active',
            'current_period_end' => now()->addDays(30),
        ]);

        $response = $this->actingAs($this->user, 'api')->getJson('/api/me');

        $response
            ->assertOk()
            ->assertJsonPath('subscription.is_subscribed', true)
            ->assertJsonPath('subscription.plan_id', $plan->id)
            ->assertJsonPath('subscription.plan_name', 'Premium')
            ->assertJsonPath('subscription.plan_type', 'premium')
            ->assertJsonPath('subscription.status', 'active')
            ->assertJsonPath('subscription.will_renew', true);
    }

    public function test_user_can_fetch_empty_billing_history(): void
    {
        $response = $this->actingAs($this->user, 'api')->getJson('/api/billing-history');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data', [])
            ->assertJsonPath('pagination.total', 0)
            ->assertJsonPath('pagination.current_page', 1);
    }

    public function test_user_can_fetch_billing_history_with_transactions(): void
    {
        $plan = $this->makePlan([
            'name' => 'Pro User',
            'billing_rate' => 29.99,
            'plan_type' => 'premium',
        ]);

        $subscription = Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_123',
            'status' => 'active',
            'current_period_start' => now(),
            'current_period_end' => now()->addMonth(),
        ]);

        $transaction = Transaction::create([
            'provider_transaction_id' => 'pi_test_123',
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'subscription_id' => $subscription->id,
            'amount' => 29.99,
            'currency' => 'usd',
            'card_brand' => 'visa',
            'card_last4' => '5675',
            'status' => 'succeeded',
            'paid_at' => now(),
        ]);

        $response = $this->actingAs($this->user, 'api')->getJson('/api/billing-history');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $transaction->id)
            ->assertJsonPath('data.0.invoice_no', sprintf('MU-%06d', $transaction->id))
            ->assertJsonPath('data.0.status', 'Paid')
            ->assertJsonPath('data.0.payment_status', 'succeeded')
            ->assertJsonPath('data.0.plan.name', 'Pro User')
            ->assertJsonPath('data.0.plan.plan_type', 'premium')
            ->assertJsonPath('data.0.payment_method', 'VISA ****5675')
            ->assertJsonPath('data.0.amount', 29.99)
            ->assertJsonPath('data.0.amount_formatted', '$29.99')
            ->assertJsonPath('data.0.has_receipt', true)
            ->assertJsonPath('data.0.issue_date', $transaction->paid_at->toIso8601String())
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('pagination.per_page', 10);
    }

    public function test_billing_history_shows_the_period_stripe_billed(): void
    {
        $plan = $this->makePlan();
        $paidAt = now()->subDays(3)->startOfSecond();
        $periodEnd = now()->addDays(27)->startOfSecond();

        Transaction::create([
            'provider_transaction_id' => 'pi_renewal',
            'provider_invoice_id' => 'in_renewal',
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'amount' => 9.99,
            'currency' => 'usd',
            'status' => 'partially_refunded',
            'refunded_amount' => 2.50,
            'paid_at' => $paidAt,
            'period_start' => $paidAt,
            'period_end' => $periodEnd,
        ]);

        $this->actingAs($this->user, 'api')->getJson('/api/billing-history')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'Partially refunded')
            ->assertJsonPath('data.0.refunded_amount', 2.5)
            ->assertJsonPath('data.0.period_start', $paidAt->toIso8601String())
            ->assertJsonPath('data.0.period_end', $periodEnd->toIso8601String())
            ->assertJsonPath('data.0.payment_platform', 'stripe');
    }

    public function test_store_purchases_show_the_store_and_have_no_stripe_receipt(): void
    {
        $plan = $this->makePlan();
        $subscription = Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'platform' => 'revenuecat',
            'store' => 'PLAY_STORE',
            'status' => 'active',
            'current_period_start' => now(),
            'current_period_end' => now()->addMonth(),
        ]);
        $transaction = Transaction::create([
            'provider_transaction_id' => 'GPA.1234',
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'subscription_id' => $subscription->id,
            'amount' => 9.99,
            'currency' => 'usd',
            'status' => 'succeeded',
            'paid_at' => now(),
        ]);

        $this->actingAs($this->user, 'api')->getJson('/api/billing-history')
            ->assertOk()
            ->assertJsonPath('data.0.payment_method', 'Google Play')
            ->assertJsonPath('data.0.has_receipt', false);

        $this->actingAs($this->user, 'api')->getJson("/api/billing-history/{$transaction->id}/receipt")
            ->assertStatus(422)
            ->assertJsonPath('message', 'This purchase was made through Google Play. Your receipt is in your Google Play account.');
    }

    public function test_member_gets_a_fresh_stripe_receipt_link_for_their_own_payment(): void
    {
        $plan = $this->makePlan();
        $transaction = Transaction::create([
            'provider_transaction_id' => 'pi_paid',
            'provider_invoice_id' => 'in_paid',
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'amount' => 9.99,
            'currency' => 'usd',
            'status' => 'succeeded',
            'paid_at' => now(),
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('receiptUrl')->once()->with('pi_paid', 'in_paid')->andReturn('https://invoice.stripe.com/i/test');
        });

        $this->actingAs($this->user, 'api')->getJson("/api/billing-history/{$transaction->id}/receipt")
            ->assertOk()
            ->assertJsonPath('data.url', 'https://invoice.stripe.com/i/test');

        $stranger = User::factory()->create(['is_verified' => true]);
        $stranger->assignRole('user');
        UserProfile::create(['user_id' => $stranger->id]);
        $this->actingAs($stranger, 'api')->getJson("/api/billing-history/{$transaction->id}/receipt")
            ->assertNotFound();
    }

    public function test_failed_payment_has_no_receipt(): void
    {
        $transaction = Transaction::create([
            'provider_transaction_id' => 'pi_failed',
            'user_id' => $this->user->id,
            'amount' => 9.99,
            'currency' => 'usd',
            'status' => 'failed',
        ]);

        $this->actingAs($this->user, 'api')->getJson("/api/billing-history/{$transaction->id}/receipt")
            ->assertStatus(422);
    }

    public function test_member_can_undo_a_scheduled_cancellation(): void
    {
        $plan = $this->makePlan();
        $subscription = Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_resume',
            'status' => 'active',
            'cancel_at_period_end' => true,
            'canceled_at' => now(),
            'ends_at' => now()->addDays(10),
            'current_period_start' => now()->subDays(20),
            'current_period_end' => now()->addDays(10),
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('cancelSubscription')->once()->with('sub_resume', false);
        });

        $this->actingAs($this->user, 'api')->postJson("/api/subscriptions/{$subscription->id}/resume")
            ->assertOk();

        $subscription->refresh();
        $this->assertFalse($subscription->cancel_at_period_end);
        $this->assertNull($subscription->canceled_at);
        $this->assertNull($subscription->ends_at);

        // Nothing left to undo, and nobody else may undo it.
        $this->actingAs($this->user, 'api')->postJson("/api/subscriptions/{$subscription->id}/resume")
            ->assertStatus(422);
        $stranger = User::factory()->create(['is_verified' => true]);
        $stranger->assignRole('user');
        UserProfile::create(['user_id' => $stranger->id]);
        $this->actingAs($stranger, 'api')->postJson("/api/subscriptions/{$subscription->id}/resume")
            ->assertForbidden();
    }

    public function test_billing_history_does_not_leak_other_user_transactions(): void
    {
        $otherUser = User::factory()->create(['is_verified' => true]);
        $plan = $this->makePlan(['name' => 'Pro User']);

        Transaction::create([
            'provider_transaction_id' => 'pi_other_user',
            'user_id' => $otherUser->id,
            'plan_id' => $plan->id,
            'amount' => 29.99,
            'currency' => 'usd',
            'status' => 'succeeded',
        ]);

        $response = $this->actingAs($this->user, 'api')->getJson('/api/billing-history');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('pagination.total', 0);
    }

    public function test_billing_history_returns_all_user_transactions(): void
    {
        $premiumPlan = $this->makePlan([
            'name' => 'Pro User',
            'billing_rate' => 29.99,
            'plan_type' => 'premium',
        ]);

        $industryPlan = $this->makePlan([
            'name' => 'Pro Industries',
            'billing_rate' => 59.99,
            'plan_type' => 'industry',
        ]);

        Transaction::create([
            'provider_transaction_id' => 'pi_prem',
            'user_id' => $this->user->id,
            'plan_id' => $premiumPlan->id,
            'amount' => 29.99,
            'currency' => 'usd',
            'status' => 'succeeded',
            'paid_at' => now(),
        ]);

        Transaction::create([
            'provider_transaction_id' => 'pi_ind',
            'user_id' => $this->user->id,
            'plan_id' => $industryPlan->id,
            'amount' => 59.99,
            'currency' => 'usd',
            'status' => 'expired',
            'paid_at' => now(),
        ]);

        $response = $this->actingAs($this->user, 'api')
            ->getJson('/api/billing-history');

        $response
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.plan.name', 'Pro Industries')
            ->assertJsonPath('data.0.status', 'Expired')
            ->assertJsonPath('data.1.plan.name', 'Pro User')
            ->assertJsonPath('data.1.status', 'Paid')
            ->assertJsonPath('pagination.total', 2);
    }

    public function test_billing_history_filters_subscription_and_boosting_tabs(): void
    {
        $plan = $this->makePlan(['name' => 'Monthly Pro']);

        $subscriptionTx = Transaction::create([
            'provider_transaction_id' => 'pi_sub_101',
            'user_id' => $this->user->id,
            'plan_id' => $plan->id,
            'amount' => 19.99,
            'currency' => 'usd',
            'card_brand' => 'visa',
            'card_last4' => '4242',
            'status' => 'succeeded',
            'paid_at' => now(),
        ]);

        $industry = Industry::create([
            'created_by' => $this->user->id,
            'name' => 'NeuroTech Corp',
            'slug' => 'neurotech-corp',
            'industry' => 'biotechnology',
        ]);

        $section = IndustrySections::create([
            'name' => 'Therapeutics',
            'industry_type' => 'biotechnology',
            'network_type' => 'neuroscience',
        ]);

        $category = IndustryCategory::create([
            'section_id' => $section->id,
            'category_name' => 'Nootropics',
        ]);

        $product = IndustryProduct::create([
            'product_id' => '108TNJ',
            'creator_id' => $this->user->id,
            'industry_id' => $industry->id,
            'network_type' => 'neuroscience',
            'industry_type' => 'biotechnology',
            'section_id' => $section->id,
            'category_id' => $category->id,
            'product_name' => 'TachistoVision Engine',
            'slug' => 'tachistovision-engine',
            'description' => 'Test product description',
            'image' => 'https://example.com/product.jpg',
            'status' => 'active',
        ]);

        $package = BoostPackage::create([
            'name' => 'Standard Boost',
            'target_entity' => 'product',
            'duration_days' => 14,
            'price' => 34.99,
            'estimated_impressions' => 5000,
            'priority_weight' => 2,
            'status' => 'active',
        ]);

        $campaign = AdCampaign::create([
            'boostable_type' => IndustryProduct::class,
            'boostable_id' => $product->id,
            'user_id' => $this->user->id,
            'industry_id' => $industry->id,
            'boost_package_id' => $package->id,
            'amount_paid' => 34.99,
            'currency' => 'USD',
            'duration_days' => 14,
            'starts_at' => now(),
            'ends_at' => now()->addDays(14),
            'status' => 'active',
            'payment_platform' => 'stripe',
        ]);

        $boostingTx = Transaction::create([
            'provider_transaction_id' => 'pi_boost_102',
            'user_id' => $this->user->id,
            'ad_campaign_id' => $campaign->id,
            'amount' => 34.99,
            'currency' => 'usd',
            'card_brand' => 'mastercard',
            'card_last4' => '8888',
            'status' => 'succeeded',
            'paid_at' => now(),
        ]);

        // 1. Default (no type query): returns ONLY subscription transactions
        $defaultResponse = $this->actingAs($this->user, 'api')
            ->getJson('/api/billing-history');

        $defaultResponse->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $subscriptionTx->id)
            ->assertJsonPath('data.0.plan.name', 'Monthly Pro')
            ->assertJsonPath('data.0.amount_formatted', '$19.99')
            ->assertJsonMissing(['type' => 'boosting']);

        // 2. type=subscription: returns ONLY subscription transactions in identical structure
        $subResponse = $this->actingAs($this->user, 'api')
            ->getJson('/api/billing-history?type=subscription');

        $subResponse->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $subscriptionTx->id)
            ->assertJsonPath('data.0.plan.name', 'Monthly Pro')
            ->assertJsonPath('data.0.invoice_no', sprintf('MU-%06d', $subscriptionTx->id))
            ->assertJsonPath('data.0.payment_method', 'VISA ****4242')
            ->assertJsonPath('data.0.amount', 19.99)
            ->assertJsonPath('data.0.amount_formatted', '$19.99');

        // 3. type=boosting: returns ONLY boosting transactions with 5-column table format
        $boostResponse = $this->actingAs($this->user, 'api')
            ->getJson('/api/billing-history?type=boosting');

        $boostResponse->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $boostingTx->id)
            ->assertJsonPath('data.0.type', 'boosting')
            ->assertJsonPath('data.0.invoice_no', sprintf('MU-%06d', $boostingTx->id))
            ->assertJsonPath('data.0.status', 'Paid')
            ->assertJsonPath('data.0.payment_method', 'Mastercard ****8888')
            ->assertJsonPath('data.0.amount', 34.99)
            ->assertJsonPath('data.0.duration_days', 14)
            ->assertJsonPath('data.0.amount_formatted', '$34.99')
            ->assertJsonPath('data.0.duration_formatted', '14 days')
            ->assertJsonPath('data.0.amount_duration_formatted', '$34.99 / 14 days')
            ->assertJsonPath('data.0.package_name', 'Standard Boost')
            ->assertJsonPath('data.0.product_id', '108TNJ')
            ->assertJsonPath('data.0.package.name', 'Standard Boost')
            ->assertJsonPath('data.0.product.product_name', 'TachistoVision Engine')
            ->assertJsonPath('data.0.product.product_id', '108TNJ')
            ->assertJsonPath('data.0.boost_period.campaign_status', 'active');
    }
}
