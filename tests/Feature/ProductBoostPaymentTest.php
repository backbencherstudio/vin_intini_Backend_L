<?php

use App\Enums\AdCampaignStatus;
use App\Enums\OtpType;
use App\Enums\PlanType;
use App\Models\AdCampaign;
use App\Models\BoostPackage;
use App\Models\Industry;
use App\Models\IndustryCategory;
use App\Models\IndustryProduct;
use App\Models\IndustrySections;
use App\Models\Otp;
use App\Models\Plan;
use App\Models\Publication;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserProfile;
use App\Notifications\BoostOtpNotification;
use App\Notifications\CampaignActivatedNotification;
use App\Notifications\CampaignAutoExpiredNotification;
use App\Notifications\CampaignPauseReminderNotification;
use App\Services\Advertising\FairPlayAdRotationService;
use App\Services\Advertising\ProductBoostProjection;
use App\Services\Billing\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;
use Stripe\Customer;
use Stripe\Event;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->userRole = Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

    $this->user = User::factory()->create(['is_verified' => true]);
    $this->user->assignRole($this->userRole);
    UserProfile::create(['user_id' => $this->user->id]);

    $this->otherUser = User::factory()->create(['is_verified' => true]);
    $this->otherUser->assignRole($this->userRole);
    UserProfile::create(['user_id' => $this->otherUser->id]);

    $this->industry = Industry::create([
        'created_by' => $this->user->id,
        'name' => 'NeuroTech Labs Inc.',
        'slug' => 'neurotech-labs-inc',
        'industry' => 'biotechnology',
    ]);

    // Boosting needs an active Industry Pro plan.
    Subscription::create([
        'user_id' => $this->user->id,
        'plan_id' => Plan::create([
            'name' => 'Industry Pro Monthly', 'plan_type' => PlanType::INDUSTRY->value, 'billing_rate' => 19.99,
            'billing_cycle' => 'monthly', 'features' => ['product_advertisement'], 'status' => 'active',
        ])->id,
        'status' => 'active',
        'current_period_start' => now()->subDay(),
        'current_period_end' => now()->addMonth(),
    ]);

    $this->section = IndustrySections::create([
        'name' => 'Therapeutics',
        'industry_type' => 'biotechnology',
        'network_type' => 'neuroscience',
    ]);

    $this->category = IndustryCategory::create([
        'section_id' => $this->section->id,
        'category_name' => 'Nootropics',
    ]);

    $this->product = IndustryProduct::create([
        'industry_id' => $this->industry->id,
        'creator_id' => $this->user->id,
        'section_id' => $this->section->id,
        'category_id' => $this->category->id,
        'network_type' => 'neuroscience',
        'industry_type' => 'biotechnology',
        'product_name' => 'SynapseBoost Pro',
        'slug' => 'synapseboost-pro',
        'description' => 'Clinical cognitive amplifier',
        'status' => 'active',
        'is_boosted' => false,
    ]);

    $this->package = BoostPackage::create([
        'name' => '7-Day Pro Surge',
        'target_entity' => 'product',
        'duration_days' => 7,
        'price' => 19.99,
        'estimated_impressions' => '5,000 - 8,000',
        'badge' => 'Featured',
        'priority_weight' => 2,
        'status' => 'active',
        'revenuecat_store_identifier_ios' => 'boost_product_7d',
        'revenuecat_store_identifier_android' => 'boost_product_7d_gp',
        'revenuecat_entitlement_identifier' => 'product_boost_7d',
    ]);
});

function seedBoostOtp(int $userId, string $otp = '1234', ?Carbon $expiresAt = null): Otp
{
    return Otp::create([
        'user_id' => $userId,
        'type' => OtpType::BOOST->value,
        'otp' => $otp,
        'expires_at' => $expiresAt ?? now()->addMinutes(3),
    ]);
}

test('advertiser can view packages with stripe key and custom slider config', function (): void {
    $response = $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/boost-packages')
        ->assertStatus(200);

    $response->assertJsonStructure([
        'success',
        'data' => [
            'stripe_public_key',
            'preset_packages',
            'custom_slider' => [
                'enabled',
                'daily_rate',
                'min_days',
                'max_days',
            ],
        ],
    ]);

    $response->assertJsonPath('data.preset_packages.0.id', $this->package->id);
    $response->assertJsonPath('data.preset_packages.0.checkout_type', 'revenuecat');
    $response->assertJsonPath('data.custom_slider.channel', 'web_only');
});

test('advertiser can preview checkout order summary with product name', function (): void {
    $response = $this->actingAs($this->user, 'api')
        ->getJson("/api/industry/products/{$this->product->id}/boost/order-summary?boost_package_id={$this->package->id}")
        ->assertStatus(200);

    $response->assertJsonPath('success', true)
        ->assertJsonPath('data.product.product_name', 'SynapseBoost Pro')
        ->assertJsonPath('data.order_summary.product_name', 'SynapseBoost Pro')
        ->assertJsonPath('data.order_summary.duration_days', 7)
        ->assertJsonPath('data.order_summary.subtotal', 19.99)
        ->assertJsonPath('data.order_summary.vat', 0)
        ->assertJsonPath('data.order_summary.vat_formatted', '$0.00')
        ->assertJsonPath('data.order_summary.total', 19.99);
});

test('order summary omits estimated impressions when package leaves it empty', function (): void {
    $this->package->update(['estimated_impressions' => null]);

    $response = $this->actingAs($this->user, 'api')
        ->getJson("/api/industry/products/{$this->product->id}/boost/order-summary?boost_package_id={$this->package->id}")
        ->assertStatus(200);

    $response->assertJsonPath('success', true)
        ->assertJsonPath('data.order_summary.estimated_impressions', null);
});

test('send otp dispatches email and rate limits subsequent requests', function (): void {
    Notification::fake();

    $response = $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/products/{$this->product->id}/boost/send-otp", [
            'checkout_type' => 'stripe',
            'boost_package_id' => $this->package->id,
        ]);

    $response->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.requires_verification', true)
        ->assertJsonPath('data.email', $this->user->email);

    Notification::assertSentTo($this->user, BoostOtpNotification::class);

    $this->assertDatabaseHas('otps', [
        'user_id' => $this->user->id,
        'type' => OtpType::BOOST->value,
    ]);

    // Subsequent request within expiry returns 429 rate limit
    $rateLimitResponse = $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/products/{$this->product->id}/boost/send-otp", [
            'checkout_type' => 'stripe',
            'boost_package_id' => $this->package->id,
        ]);

    $rateLimitResponse->assertStatus(429)
        ->assertJsonPath('success', false);
});

test('advertiser can resend otp after cooldown', function (): void {
    Notification::fake();

    seedBoostOtp($this->user->id, '1111');
    Carbon::setTestNow(now()->addSeconds(65));

    $response = $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/products/{$this->product->id}/boost/resend-otp", [
            'boost_package_id' => $this->package->id,
        ]);

    $response->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.cooldown_seconds', 60);

    Notification::assertSentTo($this->user, BoostOtpNotification::class);

    Carbon::setTestNow();
});

test('send otp with revenuecat returns 422 info message', function (): void {
    $response = $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/products/{$this->product->id}/boost/send-otp", [
            'checkout_type' => 'revenuecat',
            'boost_package_id' => $this->package->id,
        ]);

    $response->assertStatus(422)
        ->assertJsonPath('success', false);
});

test('mobile revenuecat purchase prohibits custom days slider', function (): void {
    $response = $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/products/{$this->product->id}/boost/purchase", [
            'checkout_type' => 'revenuecat',
            'custom_days' => 5,
            'revenuecat_transaction_id' => 'rc_store_trans_custom_err',
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['custom_days'])
        ->assertJsonPath('errors.custom_days.0', 'Custom duration boosting is only available for web checkout via Stripe. Mobile app purchases must select a preset boost package.');
});

test('boost purchase validates required fields including otp for stripe', function (): void {
    $response = $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/products/{$this->product->id}/boost/purchase", [
            'checkout_type' => 'stripe',
            'boost_package_id' => $this->package->id,
            'payment_method' => 'pm_card_visa',
        ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['otp']);
});

test('boost purchase with invalid or expired otp returns 400', function (): void {
    seedBoostOtp($this->user->id, '9999');

    $response = $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/products/{$this->product->id}/boost/purchase", [
            'checkout_type' => 'stripe',
            'boost_package_id' => $this->package->id,
            'payment_method' => 'pm_card_visa',
            'otp' => '0000',
        ]);

    $response->assertStatus(400)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'Invalid OTP.');
});

test('unauthorized user cannot boost someone else product', function (): void {
    $response = $this->actingAs($this->otherUser, 'api')
        ->postJson("/api/industry/products/{$this->product->id}/boost/purchase", [
            'checkout_type' => 'stripe',
            'boost_package_id' => $this->package->id,
            'payment_method' => 'pm_card_visa',
            'otp' => '1234',
        ]);

    $response->assertStatus(403)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'You are not authorized to boost this product.');
});

test('advertiser can purchase boost with direct stripe elements card payment and otp', function (): void {
    Notification::fake();
    seedBoostOtp($this->user->id, '1234');

    $this->mock(StripeService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('getOrCreateCustomer')->once()->andReturn(
            Customer::constructFrom(['id' => 'cus_mock_adv']),
        );
        $mock->shouldReceive('attachPaymentMethod')->once()
            ->with('pm_card_visa', 'cus_mock_adv')
            ->andReturn(PaymentMethod::constructFrom(['id' => 'pm_card_visa']));
        $mock->shouldReceive('createPaymentIntent')->once()
            ->with(
                1999,
                'usd',
                'cus_mock_adv',
                'pm_card_visa',
                Mockery::type('array'),
                true,
                null,
                Mockery::pattern('/^Product boost: .+, \d+ days \(.+\)$/'),
            )
            ->andReturn(PaymentIntent::constructFrom([
                'id' => 'pi_mock_boost_123',
                'status' => 'succeeded',
                'amount' => 1999,
                'currency' => 'usd',
                'payment_method' => [
                    'card' => [
                        'brand' => 'visa',
                        'last4' => '4242',
                    ],
                ],
            ]));
    });

    $response = $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/products/{$this->product->id}/boost/purchase", [
            'checkout_type' => 'stripe',
            'boost_package_id' => $this->package->id,
            'payment_method' => 'pm_card_visa',
            'network_type' => 'neuroscience',
            'otp' => '1234',
        ]);

    $response->assertStatus(201)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.requires_action', false)
        ->assertJsonPath('data.campaign.status', 'active')
        ->assertJsonPath('data.campaign.amount_paid', '19.99')
        ->assertJsonPath('data.product.is_boosted', true)
        ->assertJsonPath('data.product.badge', 'Sponsored');

    // Database assertions
    $this->assertDatabaseHas('ad_campaigns', [
        'boostable_id' => $this->product->id,
        'boostable_type' => IndustryProduct::class,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'status' => AdCampaignStatus::ACTIVE->value,
        'stripe_payment_intent_id' => 'pi_mock_boost_123',
        'payment_platform' => 'stripe',
        'duration_days' => 7,
    ]);

    $this->assertDatabaseHas('transactions', [
        'user_id' => $this->user->id,
        'provider_transaction_id' => 'pi_mock_boost_123',
        'status' => 'succeeded',
        'amount' => 19.99,
        'card_brand' => 'visa',
        'card_last4' => '4242',
    ]);

    // OTP was consumed and deleted
    $this->assertDatabaseMissing('otps', [
        'user_id' => $this->user->id,
        'type' => OtpType::BOOST->value,
    ]);

    $this->product->refresh();
    expect($this->product->is_boosted)->toBeTrue()
        ->and($this->product->boost_score)->toBe(2)
        ->and($this->product->boost_expires_at)->not->toBeNull();

    Notification::assertSentTo($this->user, CampaignActivatedNotification::class);
});

test('stripe payment returning requires_action yields client secret and pending campaign', function (): void {
    seedBoostOtp($this->user->id, '1234');

    $this->mock(StripeService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('getOrCreateCustomer')->once()->andReturn(
            Customer::constructFrom(['id' => 'cus_mock_3ds']),
        );
        $mock->shouldReceive('attachPaymentMethod')->once()
            ->with('pm_card_threeDSecureRequired', 'cus_mock_3ds')
            ->andReturn(PaymentMethod::constructFrom(['id' => 'pm_card_threeDSecureRequired']));
        $mock->shouldReceive('createPaymentIntent')->once()
            ->andReturn(PaymentIntent::constructFrom([
                'id' => 'pi_3ds_challenge_456',
                'status' => 'requires_action',
                'client_secret' => 'pi_3ds_challenge_456_secret',
            ]));
    });

    $response = $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/products/{$this->product->id}/boost/purchase", [
            'checkout_type' => 'stripe',
            'boost_package_id' => $this->package->id,
            'payment_method' => 'pm_card_threeDSecureRequired',
            'otp' => '1234',
        ]);

    $response->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.requires_action', true)
        ->assertJsonPath('data.payment_intent_client_secret', 'pi_3ds_challenge_456_secret')
        ->assertJsonPath('data.payment_status', 'requires_action');

    $this->assertDatabaseHas('ad_campaigns', [
        'boostable_id' => $this->product->id,
        'status' => AdCampaignStatus::PENDING->value,
        'stripe_payment_intent_id' => 'pi_3ds_challenge_456',
    ]);

    $this->assertDatabaseHas('transactions', [
        'provider_transaction_id' => 'pi_3ds_challenge_456',
        'status' => 'pending',
    ]);
});

test('advertiser can confirm 3ds payment intent after modal authentication', function (): void {
    Notification::fake();

    // Seed pending campaign and transaction
    $campaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'ad_type' => 'product',
        'network_type' => 'both',
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'status' => AdCampaignStatus::PENDING,
        'stripe_payment_intent_id' => 'pi_3ds_confirmed_789',
        'payment_platform' => 'stripe',
    ]);

    Transaction::create([
        'user_id' => $this->user->id,
        'ad_campaign_id' => $campaign->id,
        'provider_transaction_id' => 'pi_3ds_confirmed_789',
        'amount' => 19.99,
        'currency' => 'usd',
        'status' => 'pending',
    ]);

    $this->mock(StripeService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('retrievePaymentIntent')
            ->once()
            ->with('pi_3ds_confirmed_789')
            ->andReturn(PaymentIntent::constructFrom([
                'id' => 'pi_3ds_confirmed_789',
                'status' => 'succeeded',
                'payment_method' => [
                    'card' => [
                        'brand' => 'mastercard',
                        'last4' => '8888',
                    ],
                ],
            ]));
    });

    $response = $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/products/{$this->product->id}/boost/confirm", [
            'payment_intent_id' => 'pi_3ds_confirmed_789',
        ]);

    $response->assertStatus(200)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.campaign.status', 'active')
        ->assertJsonPath('data.product.is_boosted', true);

    $this->assertDatabaseHas('ad_campaigns', [
        'id' => $campaign->id,
        'status' => AdCampaignStatus::ACTIVE->value,
    ]);

    $this->assertDatabaseHas('transactions', [
        'provider_transaction_id' => 'pi_3ds_confirmed_789',
        'status' => 'succeeded',
        'card_brand' => 'mastercard',
        'card_last4' => '8888',
    ]);

    Notification::assertSentTo($this->user, CampaignActivatedNotification::class);
});

test('advertiser can purchase custom duration slider boost plan with otp', function (): void {
    Notification::fake();
    seedBoostOtp($this->user->id, '1234');

    $this->mock(StripeService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('getOrCreateCustomer')->once()->andReturn(
            Customer::constructFrom(['id' => 'cus_mock_slider']),
        );
        $mock->shouldReceive('attachPaymentMethod')->once()->andReturn(
            PaymentMethod::constructFrom(['id' => 'pm_custom_slider'])
        );
        $mock->shouldReceive('createPaymentIntent')->once()
            ->with(
                1500, // 5 days @ $3.00/day = $15.00 => 1500 cents
                'usd',
                'cus_mock_slider',
                'pm_custom_slider',
                Mockery::type('array'),
                true,
                null,
                Mockery::pattern('/^Product boost: Custom, 5 days/'),
            )
            ->andReturn(PaymentIntent::constructFrom([
                'id' => 'pi_slider_5d',
                'status' => 'succeeded',
                'amount' => 1500,
                'currency' => 'usd',
                'payment_method' => [
                    'card' => ['brand' => 'visa', 'last4' => '1111'],
                ],
            ]));
    });

    $response = $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/products/{$this->product->id}/boost/purchase", [
            'checkout_type' => 'stripe',
            'custom_days' => 5,
            'payment_method' => 'pm_custom_slider',
            'otp' => '1234',
        ]);

    $response->assertStatus(201)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.campaign.duration_days', 5)
        ->assertJsonPath('data.campaign.amount_paid', '15.00');

    $this->assertDatabaseHas('ad_campaigns', [
        'boostable_id' => $this->product->id,
        'duration_days' => 5,
        'amount_paid' => 15.00,
        'status' => AdCampaignStatus::ACTIVE->value,
    ]);

    Notification::assertSentTo($this->user, CampaignActivatedNotification::class);
});

test('mobile app can activate boost via revenuecat in-app purchase without email otp', function (): void {
    Notification::fake();

    $response = $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/products/{$this->product->id}/boost/purchase", [
            'checkout_type' => 'revenuecat',
            'boost_package_id' => $this->package->id,
            'revenuecat_transaction_id' => 'rc_store_trans_987654321',
        ]);

    $response->assertStatus(201)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.campaign.status', 'active')
        ->assertJsonPath('data.campaign.payment_platform', 'revenuecat')
        ->assertJsonPath('data.campaign.revenuecat_transaction_id', 'rc_store_trans_987654321')
        ->assertJsonPath('data.product.is_boosted', true);

    $this->assertDatabaseHas('ad_campaigns', [
        'boostable_id' => $this->product->id,
        'payment_platform' => 'revenuecat',
        'revenuecat_transaction_id' => 'rc_store_trans_987654321',
        'status' => AdCampaignStatus::ACTIVE->value,
        'amount_paid' => 19.99,
    ]);

    $this->assertDatabaseHas('transactions', [
        'provider_transaction_id' => 'rc_store_trans_987654321',
        'status' => 'succeeded',
        'amount' => 19.99,
    ]);

    Notification::assertSentTo($this->user, CampaignActivatedNotification::class);

    // Test idempotency: Sending the same transaction id again should not create a duplicate
    $secondResponse = $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/products/{$this->product->id}/boost/purchase", [
            'checkout_type' => 'revenuecat',
            'boost_package_id' => $this->package->id,
            'revenuecat_transaction_id' => 'rc_store_trans_987654321',
        ]);

    $secondResponse->assertStatus(201);
    expect(AdCampaign::where('revenuecat_transaction_id', 'rc_store_trans_987654321')->count())->toBe(1);
});

test('advertiser can view product boost campaigns list and metrics', function (): void {
    AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'ad_type' => 'product',
        'network_type' => 'neuroscience',
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now(),
        'ends_at' => now()->addDays(7),
        'status' => AdCampaignStatus::ACTIVE,
        'total_impressions' => 1500,
        'total_clicks' => 85,
    ]);

    $response = $this->actingAs($this->user, 'api')
        ->getJson("/api/industry/products/{$this->product->id}/boost/campaigns")
        ->assertStatus(200);

    $response->assertJsonStructure([
        'success',
        'data' => [
            'metrics' => [
                'total_campaigns',
                'active_campaigns',
                'total_impressions',
                'total_clicks',
                'total_spend',
                'current_is_boosted',
            ],
            'campaigns',
        ],
    ]);

    $response->assertJsonPath('data.metrics.total_campaigns', 1)
        ->assertJsonPath('data.metrics.active_campaigns', 1)
        ->assertJsonPath('data.metrics.total_impressions', 1500)
        ->assertJsonPath('data.metrics.total_clicks', 85)
        ->assertJsonPath('data.metrics.total_spend', 19.99);
});

test('advertiser can pause and resume campaign with clock freeze', function (): void {
    $this->product->update(['is_boosted' => true, 'boost_expires_at' => now()->addDays(5)]);

    $campaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'ad_type' => 'product',
        'network_type' => 'neuroscience',
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 5,
        'starts_at' => now()->subDays(2),
        'ends_at' => now()->addDays(3),
        'status' => AdCampaignStatus::ACTIVE,
    ]);

    // 1. Pause campaign
    $pauseResponse = $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/boost/campaigns/{$campaign->id}/pause")
        ->assertStatus(200);

    $pauseResponse->assertJsonPath('success', true)
        ->assertJsonPath('data.campaign.status', 'paused');

    $this->product->refresh();
    expect($this->product->is_boosted)->toBeFalse();

    // 2. Resume campaign
    $resumeResponse = $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/boost/campaigns/{$campaign->id}/resume")
        ->assertStatus(200);

    $resumeResponse->assertJsonPath('success', true)
        ->assertJsonPath('data.campaign.status', 'active');

    $this->product->refresh();
    expect($this->product->is_boosted)->toBeTrue();
});

test('clean expired boosts command marks expired campaigns completed and unsets product boost', function (): void {
    $this->product->update(['is_boosted' => true, 'boost_expires_at' => now()->subMinute(), 'is_new_release' => true, 'new_release_expires_at' => now()->subMinute()]);

    $campaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'ad_type' => 'product',
        'network_type' => 'neuroscience',
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now()->subDays(8),
        'ends_at' => now()->subHour(),
        'status' => AdCampaignStatus::ACTIVE,
    ]);

    $this->artisan('boost:clean-expired')->assertExitCode(0);

    $campaign->refresh();
    expect($campaign->status)->toEqual(AdCampaignStatus::COMPLETED);

    $this->product->refresh();
    expect($this->product->is_boosted)->toBeFalse()
        ->and($this->product->is_new_release)->toBeFalse();
});

test('paused campaign triggers 3-day reminder email at day 27', function (): void {
    Notification::fake();

    $campaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'ad_type' => 'product',
        'network_type' => 'neuroscience',
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now()->subDays(30),
        'ends_at' => now()->addDays(5),
        'paused_at' => now()->subDays(27),
        'paused_reminder_stage' => 0,
        'status' => AdCampaignStatus::PAUSED,
    ]);

    $this->artisan('boost:clean-expired')->assertExitCode(0);

    Notification::assertSentTo($this->user, CampaignPauseReminderNotification::class, fn ($notification): bool => $notification->daysRemaining === 3);

    $campaign->refresh();
    expect($campaign->paused_reminder_stage)->toBe(1)
        ->and($campaign->status)->toEqual(AdCampaignStatus::PAUSED);
});

test('paused campaign triggers final 24-hour reminder email at day 29', function (): void {
    Notification::fake();

    $campaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'ad_type' => 'product',
        'network_type' => 'neuroscience',
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now()->subDays(30),
        'ends_at' => now()->addDays(5),
        'paused_at' => now()->subDays(29),
        'paused_reminder_stage' => 1,
        'status' => AdCampaignStatus::PAUSED,
    ]);

    $this->artisan('boost:clean-expired')->assertExitCode(0);

    Notification::assertSentTo($this->user, CampaignPauseReminderNotification::class, fn ($notification): bool => $notification->daysRemaining === 1);

    $campaign->refresh();
    expect($campaign->paused_reminder_stage)->toBe(2);
});

test('paused campaign exceeding 30-day enterprise pause policy is auto-completed and user is emailed', function (): void {
    Notification::fake();

    $campaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'ad_type' => 'product',
        'network_type' => 'neuroscience',
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now()->subDays(40),
        'ends_at' => now()->addDays(5),
        'paused_at' => now()->subDays(31),
        'paused_reminder_stage' => 2,
        'status' => AdCampaignStatus::PAUSED,
    ]);

    $this->artisan('boost:clean-expired')->assertExitCode(0);

    Notification::assertSentTo($this->user, CampaignAutoExpiredNotification::class);

    $campaign->refresh();
    expect($campaign->status)->toEqual(AdCampaignStatus::COMPLETED)
        ->and($campaign->paused_at)->toBeNull();
});

test('all boost email templates share identical header logo, footer, and styling', function (): void {
    $campaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'ad_type' => 'product',
        'network_type' => 'neuroscience',
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now(),
        'ends_at' => now()->addDays(7),
        'status' => AdCampaignStatus::ACTIVE,
    ]);

    // 1. Activation Confirmation Mail
    $activatedHtml = (new CampaignActivatedNotification($campaign))->toMail($this->user)->render();
    expect($activatedHtml)->toContain('assets/img/logo.png')
        ->and($activatedHtml)->toContain('Your Boost Campaign is Now Live!')
        ->and($activatedHtml)->toContain('SynapseBoost Pro')
        ->and($activatedHtml)->toContain('$19.99')
        ->and($activatedHtml)->toContain('A Brain Health Community');

    // 2. OTP Mail
    $otpHtml = (new BoostOtpNotification('4321'))->toMail($this->user)->render();
    expect($otpHtml)->toContain('assets/img/logo.png')
        ->and($otpHtml)->toContain('Confirm Your Boost Campaign')
        ->and($otpHtml)->toContain('4321')
        ->and($otpHtml)->toContain('A Brain Health Community');

    // 3. Pause Reminder Mail
    $reminderHtml = (new CampaignPauseReminderNotification($campaign, 3))->toMail($this->user)->render();
    expect($reminderHtml)->toContain('assets/img/logo.png')
        ->and($reminderHtml)->toContain('Your Boost Campaign is Paused')
        ->and($reminderHtml)->toContain('3 days remaining')
        ->and($reminderHtml)->toContain('A Brain Health Community');

    // 4. Auto Expired Mail
    $expiredHtml = (new CampaignAutoExpiredNotification($campaign))->toMail($this->user)->render();
    expect($expiredHtml)->toContain('assets/img/logo.png')
        ->and($expiredHtml)->toContain('Boost Campaign Expired')
        ->and($expiredHtml)->toContain('A Brain Health Community');
});

test('industry advertiser can list all their boost campaigns with aggregate metrics', function (): void {
    $campaign1 = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'ad_type' => 'product',
        'network_type' => 'neuroscience',
        'amount_paid' => 50.00,
        'currency' => 'USD',
        'duration_days' => 7,
        'total_impressions' => 1200,
        'total_clicks' => 60,
        'starts_at' => now(),
        'ends_at' => now()->addDays(7),
        'status' => AdCampaignStatus::ACTIVE,
    ]);

    $campaign2 = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'ad_type' => 'product',
        'network_type' => 'neuroscience',
        'amount_paid' => 30.00,
        'currency' => 'USD',
        'duration_days' => 5,
        'total_impressions' => 800,
        'total_clicks' => 40,
        'starts_at' => now()->subDays(10),
        'ends_at' => now()->subDays(5),
        'status' => AdCampaignStatus::COMPLETED,
    ]);

    $response = $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/boost-campaigns')
        ->assertStatus(200);

    $response->assertJsonPath('success', true)
        ->assertJsonPath('data.metrics.total_campaigns', 2)
        ->assertJsonPath('data.metrics.active_campaigns', 1)
        ->assertJsonPath('data.metrics.completed_campaigns', 1)
        ->assertJsonPath('data.metrics.total_impressions', 2000)
        ->assertJsonPath('data.metrics.total_clicks', 100)
        ->assertJsonPath('data.metrics.average_ctr', 5)
        ->assertJsonPath('data.metrics.total_spend', 80)
        ->assertJsonPath('data.metrics.total_spend_formatted', '$80.00');

    // Filter by active
    $activeResponse = $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/boost-campaigns?status=active')
        ->assertStatus(200);

    $activeResponse->assertJsonPath('success', true);
    expect($activeResponse->json('data.campaigns.data'))->toHaveCount(1)
        ->and($activeResponse->json('data.campaigns.data.0.id'))->toBe($campaign1->id);
});

test('my listings returns boost_status active, paused, and inactive with campaign id', function (): void {
    $plan = Plan::create([
        'name' => 'Pro Industry Plan',
        'plan_type' => PlanType::INDUSTRY->value,
        'billing_rate' => 99.00,
        'billing_cycle' => 'monthly',
        'features' => ['advertisements'],
        'status' => 'active',
    ]);

    Subscription::create([
        'user_id' => $this->user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'current_period_start' => now()->subDay(),
        'current_period_end' => now()->addMonth(),
    ]);

    // 1. $this->product is boosted and active
    $this->product->update([
        'is_boosted' => true,
        'boost_expires_at' => now()->addDays(5),
    ]);

    $activeCampaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'amount_paid' => 19.99,
        'duration_days' => 5,
        'starts_at' => now(),
        'ends_at' => now()->addDays(5),
        'status' => AdCampaignStatus::ACTIVE,
    ]);

    // 2. Create another product that is paused
    $pausedProduct = IndustryProduct::create([
        'creator_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'section_id' => $this->section->id,
        'category_id' => $this->category->id,
        'network_type' => 'neuroscience',
        'industry_type' => 'biotechnology',
        'product_name' => 'Paused Product',
        'slug' => 'paused-product-123',
        'description' => 'Paused product description',
        'status' => 'active',
        'is_boosted' => false,
        'boost_expires_at' => now()->addDays(3),
    ]);

    $pausedCampaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $pausedProduct->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'amount_paid' => 19.99,
        'duration_days' => 5,
        'starts_at' => now()->subDays(2),
        'ends_at' => now()->addDays(3),
        'paused_at' => now(),
        'status' => AdCampaignStatus::PAUSED,
    ]);

    // 3. Create another product that is unboosted
    $unboostedProduct = IndustryProduct::create([
        'creator_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'section_id' => $this->section->id,
        'category_id' => $this->category->id,
        'network_type' => 'neuroscience',
        'industry_type' => 'biotechnology',
        'product_name' => 'Unboosted Product',
        'slug' => 'unboosted-product-456',
        'description' => 'Unboosted product description',
        'status' => 'active',
        'is_boosted' => false,
    ]);

    $response = $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/products/my-listings')
        ->assertOk();

    $items = collect($response->json('data'));

    $activeItem = $items->firstWhere('id', $this->product->id);
    expect($activeItem['boost_status'])->toBe('active')
        ->and($activeItem['is_boosted'])->toBeTrue()
        ->and($activeItem['ad_campaign_id'])->toBe($activeCampaign->id);

    $pausedItem = $items->firstWhere('id', $pausedProduct->id);
    expect($pausedItem['boost_status'])->toBe('paused')
        ->and($pausedItem['is_boosted'])->toBeFalse()
        ->and($pausedItem['ad_campaign_id'])->toBe($pausedCampaign->id)
        ->and($pausedItem['boost_days_left'])->toBe(3);

    $unboostedItem = $items->firstWhere('id', $unboostedProduct->id);
    expect($unboostedItem['boost_status'])->toBe('inactive')
        ->and($unboostedItem['is_boosted'])->toBeFalse()
        ->and($unboostedItem['ad_campaign_id'])->toBeNull();

    // My Listings is newest first, boosted or not (see IndustryProductTest's chronological order test).
    expect($response->json('data.0.id'))->toBe($unboostedProduct->id);

    // Test filter by boost_status=paused
    $filtered = $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/products/my-listings?boost_status=paused')
        ->assertOk();
    expect($filtered->json('data'))->toHaveCount(1)
        ->and($filtered->json('data.0.id'))->toBe($pausedProduct->id);

    // When boost expires, the product returns to its regular chronological order (newest ID first)
    $this->product->update([
        'is_boosted' => false,
        'boost_expires_at' => now()->subMinute(),
    ]);

    $expiredResponse = $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/products/my-listings')
        ->assertOk();

    expect($expiredResponse->json('data.0.id'))->toBe($unboostedProduct->id)
        ->and($expiredResponse->json('data.1.id'))->toBe($pausedProduct->id)
        ->and($expiredResponse->json('data.2.id'))->toBe($this->product->id);
});

test('advertiser boost campaigns returns accurate remaining hours text when under 24 hours matching product listings', function (): void {
    $plan = Plan::create([
        'name' => 'Pro Industry Plan',
        'plan_type' => PlanType::INDUSTRY->value,
        'billing_rate' => 99.00,
        'billing_cycle' => 'monthly',
        'features' => ['advertisements'],
        'status' => 'active',
    ]);

    Subscription::create([
        'user_id' => $this->user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'current_period_start' => now()->subDay(),
        'current_period_end' => now()->addMonth(),
    ]);

    // Set product with 9 hours left
    $this->product->update([
        'is_boosted' => true,
        'boost_expires_at' => now()->addHours(9),
    ]);

    $campaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'amount_paid' => 19.99,
        'duration_days' => 3,
        'starts_at' => now()->subDays(2)->subHours(15),
        'ends_at' => now()->addHours(9),
        'status' => AdCampaignStatus::ACTIVE,
    ]);

    // 1. Check Product Listings
    $prodResponse = $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/products/my-listings')
        ->assertOk();

    $prodItem = collect($prodResponse->json('data'))->firstWhere('id', $this->product->id);
    expect($prodItem['boost_remaining_text'])->toBe('9 hours left')
        ->and($prodItem['boost_days_left'])->toBe(1);

    // 2. Check Advertise Campaigns Listings
    $adResponse = $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/boost-campaigns')
        ->assertOk();

    $campItem = collect($adResponse->json('data.campaigns.data'))->firstWhere('id', $campaign->id);
    expect($campItem['remaining_hours'])->toBe(9)
        ->and($campItem['remaining_days'])->toBe(1)
        ->and($campItem['remaining_text'])->toBe('9 hours left')
        ->and($campItem['boost_remaining_text'])->toBe('9 hours left')
        ->and($campItem['boostable']['boost_remaining_text'])->toBe('9 hours left');
});

test('boost-campaigns auto-expires overdue campaigns and reflects real impression and click increments', function (): void {
    $overdueCampaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'ad_type' => 'product',
        'network_type' => 'psychology',
        'placements' => ['newsfeed'],
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 3,
        'starts_at' => now()->subDays(4),
        'ends_at' => now()->subHour(),
        'status' => AdCampaignStatus::ACTIVE,
        'total_impressions' => 0,
        'total_clicks' => 0,
    ]);

    $activeCampaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'ad_type' => 'product',
        'network_type' => 'psychology',
        'placements' => ['newsfeed'],
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addDays(7),
        'status' => AdCampaignStatus::ACTIVE,
        'total_impressions' => 0,
        'total_clicks' => 0,
    ]);

    // Viewer records an impression and a click on the active campaign
    $viewer = User::factory()->create(['is_verified' => true]);
    $viewer->assignRole('user');

    $this->actingAs($viewer, 'api')
        ->postJson('/api/advertisements/impressions', [
            'campaign_ids' => [$activeCampaign->id],
            'placement' => 'newsfeed',
        ])
        ->assertOk()
        ->assertJsonPath('recorded_count', 1);

    $this->actingAs($viewer, 'api')
        ->postJson("/api/advertisements/{$activeCampaign->id}/click", [
            'placement' => 'newsfeed',
        ])
        ->assertOk()
        ->assertJsonPath('data.total_clicks', 1);

    $res = $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/boost-campaigns')
        ->assertOk();

    expect($overdueCampaign->fresh()->status)->toBe(AdCampaignStatus::COMPLETED)
        ->and($res->json('data.metrics.active_campaigns'))->toBe(1)
        ->and($res->json('data.metrics.completed_campaigns'))->toBe(1)
        ->and($res->json('data.metrics.total_impressions'))->toBe(1)
        ->and($res->json('data.metrics.total_clicks'))->toBe(1)
        ->and($res->json('data.metrics.impressions_growth.badge'))->toBe('+100%')
        ->and($res->json('data.metrics.clicks_growth.badge'))->toBe('+100%');
});

test('boost-campaigns filters by ad_type and network_type', function (): void {
    $productPsychCampaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'ad_type' => 'product',
        'network_type' => 'psychology',
        'placements' => ['newsfeed'],
        'amount_paid' => 9.00,
        'currency' => 'USD',
        'duration_days' => 3,
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addDays(3),
        'status' => AdCampaignStatus::ACTIVE,
    ]);

    $neuroPublication = Publication::create([
        'creator_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'network_type' => 'neuroscience',
        'publication_type' => 'case_studies_clinical_publications',
        'publication_focus' => 'Cognitive Neuroscience',
        'title' => 'Neuroscience Boosted Study',
        'slug' => 'neuroscience-boosted-study',
        'authors' => 'Dr. Test',
        'abstract' => 'Study summary',
        'status' => 'published',
        'is_boosted' => true,
        'boost_expires_at' => now()->addDays(5),
    ]);

    $publicationNeuroCampaign = AdCampaign::create([
        'boostable_type' => Publication::class,
        'boostable_id' => $neuroPublication->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'ad_type' => 'publication',
        'network_type' => 'neuroscience',
        'placements' => ['publication_feed', 'newsfeed'],
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addDays(7),
        'status' => AdCampaignStatus::ACTIVE,
    ]);

    $byProduct = $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/boost-campaigns?ad_type=product')
        ->assertOk();
    expect(collect($byProduct->json('data.campaigns.data'))->pluck('id')->all())
        ->toContain($productPsychCampaign->id)
        ->not->toContain($publicationNeuroCampaign->id);

    $byPublication = $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/boost-campaigns?ad_type=publication')
        ->assertOk();
    expect(collect($byPublication->json('data.campaigns.data'))->pluck('id')->all())
        ->toContain($publicationNeuroCampaign->id)
        ->not->toContain($productPsychCampaign->id);

    $byPsych = $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/boost-campaigns?network_type=psychology')
        ->assertOk();
    expect(collect($byPsych->json('data.campaigns.data'))->pluck('id')->all())
        ->toContain($productPsychCampaign->id)
        ->not->toContain($publicationNeuroCampaign->id);

    $byNeuroPub = $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/boost-campaigns?ad_type=publication&network_type=neuroscience')
        ->assertOk();
    expect(collect($byNeuroPub->json('data.campaigns.data'))->pluck('id')->all())
        ->toContain($publicationNeuroCampaign->id)
        ->not->toContain($productPsychCampaign->id);
});

test('a publication boost paid with 3d secure starts once the payment is confirmed', function (): void {
    $publication = Publication::factory()->peerReviewed($this->user)->create(['network_type' => 'psychology']);
    $campaign = AdCampaign::create([
        'boostable_type' => Publication::class,
        'boostable_id' => $publication->id,
        'user_id' => $this->user->id,
        'ad_type' => 'publication',
        'network_type' => 'psychology',
        'placements' => ['publication_feed', 'newsfeed'],
        'amount_paid' => 9.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'status' => AdCampaignStatus::PENDING,
        'stripe_payment_intent_id' => 'pi_pub_3ds',
        'payment_platform' => 'stripe',
    ]);

    $this->mock(StripeService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('retrievePaymentIntent')->once()->with('pi_pub_3ds')
            ->andReturn(PaymentIntent::constructFrom(['id' => 'pi_pub_3ds', 'status' => 'succeeded']));
    });

    $this->actingAs($this->user, 'api')
        ->postJson("/api/publications/{$publication->id}/boost/confirm", ['payment_intent_id' => 'pi_pub_3ds'])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.publication.is_boosted', true);

    expect($campaign->fresh()->status)->toBe(AdCampaignStatus::ACTIVE);
});

test('a boost refunded in full in stripe stops showing', function (): void {
    $campaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'ad_type' => 'product',
        'network_type' => 'neuroscience',
        'placements' => ['product_feed', 'newsfeed'],
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now(),
        'ends_at' => now()->addDays(7),
        'status' => AdCampaignStatus::ACTIVE,
        'stripe_payment_intent_id' => 'pi_boost_refund',
        'payment_platform' => 'stripe',
    ]);
    ProductBoostProjection::projectFor($this->product);
    expect($this->product->fresh()->is_boosted)->toBeTrue();

    Transaction::create([
        'provider_transaction_id' => 'pi_boost_refund', 'user_id' => $this->user->id, 'ad_campaign_id' => $campaign->id,
        'amount' => 19.99, 'currency' => 'usd', 'status' => 'succeeded', 'paid_at' => now(),
    ]);

    $refund = fn (int $refunded) => Event::constructFrom([
        'id' => 'evt_boost_refund_'.$refunded,
        'type' => 'charge.refunded',
        'data' => ['object' => ['id' => 'ch_boost', 'payment_intent' => 'pi_boost_refund', 'amount' => 1999, 'amount_refunded' => $refunded, 'currency' => 'usd']],
    ]);
    $events = [$refund(500), $refund(1999)];
    $this->mock(StripeService::class, function (MockInterface $mock) use ($events): void {
        $mock->shouldReceive('constructEvent')->twice()->andReturn(...$events);
    });
    $postRefund = fn () => $this->postJson('/api/webhooks/stripe', [], ['Stripe-Signature' => 't=1,v1=test'])->assertOk();

    // A partial refund keeps the boost running.
    $postRefund();
    expect($campaign->fresh()->status)->toBe(AdCampaignStatus::ACTIVE);

    $postRefund();
    expect($campaign->fresh()->status)->toBe(AdCampaignStatus::CANCELLED)
        ->and($this->product->fresh()->is_boosted)->toBeFalse();
});

test('where a boost shows comes from the package, not from the request', function (): void {
    Notification::fake();
    seedBoostOtp($this->user->id, '1234');
    $this->package->update(['placements' => ['product_feed']]);

    $this->mock(StripeService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('getOrCreateCustomer')->once()->andReturn(Customer::constructFrom(['id' => 'cus_place']));
        $mock->shouldReceive('attachPaymentMethod')->once()->andReturn(PaymentMethod::constructFrom(['id' => 'pm_card_visa']));
        $mock->shouldReceive('createPaymentIntent')->once()
            ->andReturn(PaymentIntent::constructFrom(['id' => 'pi_place', 'status' => 'succeeded', 'amount' => 1999, 'currency' => 'usd']));
    });

    $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/products/{$this->product->id}/boost/purchase", [
            'checkout_type' => 'stripe',
            'boost_package_id' => $this->package->id,
            'payment_method' => 'pm_card_visa',
            'otp' => '1234',
            'placements' => ['product_feed', 'newsfeed'],
        ])
        ->assertCreated();

    expect(AdCampaign::where('stripe_payment_intent_id', 'pi_place')->first()->placements)
        ->toBe($this->package->fresh()->resolvedPlacements());
});

test('a second boost payment while the first is still running is refused without charging', function (): void {
    seedBoostOtp($this->user->id, '1234');
    $this->mock(StripeService::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('createPaymentIntent');
    });

    $firstPayment = Cache::lock('boost-purchase:'.$this->user->id, 120);
    $firstPayment->get();

    $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/products/{$this->product->id}/boost/purchase", [
            'checkout_type' => 'stripe',
            'boost_package_id' => $this->package->id,
            'payment_method' => 'pm_card_visa',
            'otp' => '1234',
        ])
        ->assertStatus(409);

    $firstPayment->release();
    expect(AdCampaign::count())->toBe(0);
});

test('ads of suspended members are not shown in the newsfeed', function (): void {
    AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'ad_type' => 'product',
        'network_type' => 'neuroscience',
        'placements' => ['product_feed', 'newsfeed'],
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now(),
        'ends_at' => now()->addDays(7),
        'status' => AdCampaignStatus::ACTIVE,
        'payment_platform' => 'stripe',
    ]);
    $rotation = app(FairPlayAdRotationService::class);
    $resolve = fn () => $rotation->resolveAdForFeed(adType: 'product', placement: 'newsfeed', userId: $this->otherUser->id, bypassFrequencyCapping: true);

    expect($resolve())->not->toBeNull();

    $this->user->update(['is_suspended' => true]);

    expect($resolve())->toBeNull();
});

test('an expired publication boost clears its boost fields', function (): void {
    $publication = Publication::factory()->peerReviewed($this->user)->create(['network_type' => 'psychology']);
    AdCampaign::create([
        'boostable_type' => Publication::class,
        'boostable_id' => $publication->id,
        'user_id' => $this->user->id,
        'ad_type' => 'publication',
        'network_type' => 'psychology',
        'placements' => ['publication_feed', 'newsfeed'],
        'amount_paid' => 9.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now()->subDays(8),
        'ends_at' => now()->subHour(),
        'status' => AdCampaignStatus::ACTIVE,
        'payment_platform' => 'stripe',
    ]);
    $publication->update(['is_boosted' => true, 'boost_expires_at' => now()->subHour(), 'boost_score' => 5]);

    $this->artisan('boost:clean-expired')->assertSuccessful();

    $publication->refresh();
    expect($publication->is_boosted)->toBeFalse()
        ->and($publication->boost_expires_at)->toBeNull()
        ->and((float) $publication->boost_score)->toBe(0.0);
});

test('advertiser cannot resume a campaign paused by an admin until an admin resumes it', function (): void {
    $admin = User::factory()->create(['is_verified' => true]);
    $admin->assignRole([$this->userRole, Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api'])]);

    $campaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
        'ad_type' => 'product',
        'network_type' => 'neuroscience',
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 5,
        'starts_at' => now()->subDays(2),
        'ends_at' => now()->addDays(3),
        'status' => AdCampaignStatus::ACTIVE,
    ]);

    $this->actingAs($admin, 'api')
        ->postJson("/api/admin/boost-campaigns/{$campaign->id}/pause")
        ->assertOk();

    expect($campaign->fresh()->paused_by_admin_at)->not->toBeNull();

    $this->actingAs($this->user, 'api')
        ->postJson("/api/industry/boost/campaigns/{$campaign->id}/resume")
        ->assertForbidden()
        ->assertJsonPath('success', false);

    expect($campaign->fresh()->status)->toBe(AdCampaignStatus::PAUSED);

    $this->actingAs($admin, 'api')
        ->postJson("/api/admin/boost-campaigns/{$campaign->id}/resume")
        ->assertOk();

    expect($campaign->fresh())
        ->status->toBe(AdCampaignStatus::ACTIVE)
        ->paused_by_admin_at->toBeNull();
});

test('my listings can be filtered by product type', function (): void {
    $psychotropic = IndustryProduct::create([
        'creator_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'section_id' => $this->section->id,
        'category_id' => $this->category->id,
        'network_type' => 'psychology',
        'industry_type' => 'psychotropics',
        'product_name' => 'Psychotropic Product',
        'slug' => 'psychotropic-product-789',
        'description' => 'Psychotropic product description',
        'status' => 'active',
    ]);

    $psychotropics = $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/products/my-listings?industry_type=Psychotropics')
        ->assertOk();
    expect(collect($psychotropics->json('data'))->pluck('id')->all())->toBe([$psychotropic->id]);

    $biotech = $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/products/my-listings?industry_type=biotechnology')
        ->assertOk();
    expect(collect($biotech->json('data'))->pluck('id'))->not->toContain($psychotropic->id)
        ->and($biotech->json('data'))->not->toBeEmpty();

    // An unknown type is ignored rather than hiding everything.
    $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/products/my-listings?industry_type=other')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});
