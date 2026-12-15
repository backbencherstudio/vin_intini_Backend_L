<?php

namespace Tests\Feature\Billing;

use App\Models\AdCampaign;
use App\Models\BoostPackage;
use App\Models\Plan;
use App\Models\Publication;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Billing\RevenueCatService;
use App\Services\Billing\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * A member who pays in the app (App Store / Google Play) and on the website (Stripe) must never be
 * billed twice, and an app purchase is only accepted once RevenueCat confirms it.
 */
class StoreAndWebBillingTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Notification::fake();

        $this->member = User::factory()->create(['is_verified' => true, 'email' => 'both-platforms@example.com']);
        $this->member->assignRole(Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']));
        UserProfile::create(['user_id' => $this->member->id]);

        $this->plan = Plan::create([
            'name' => 'Premium Monthly', 'plan_type' => 'premium', 'billing_rate' => 4.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['job_applications'],
            'stripe_product_id' => 'prod_p', 'stripe_price_id' => 'price_p',
            'revenuecat_store_identifier_ios' => 'premium_monthly',
        ]);
    }

    private function storeSubscription(array $overrides = []): Subscription
    {
        return Subscription::create(array_merge([
            'user_id' => $this->member->id,
            'plan_id' => $this->plan->id,
            'platform' => 'revenuecat',
            'provider_subscription_id' => 'orig_store',
            'provider_customer_id' => (string) $this->member->id,
            'product_id' => 'premium_monthly',
            'store' => 'APP_STORE',
            'status' => 'active',
            'current_period_start' => now()->subDays(5),
            'current_period_end' => now()->addDays(25),
        ], $overrides));
    }

    private function sendCheckoutCode(): TestResponse
    {
        return $this->actingAs($this->member, 'api')
            ->postJson('/api/subscriptions/send-otp', ['plan_id' => $this->plan->id, 'checkout_type' => 'stripe']);
    }

    public function test_an_app_subscriber_is_sent_to_the_store_instead_of_buying_on_the_web(): void
    {
        $this->storeSubscription();

        $this->sendCheckoutCode()
            ->assertUnprocessable()
            ->assertJsonPath('data.reason', 'store_subscription')
            ->assertJsonPath('data.manageUrl', 'https://apps.apple.com/account/subscriptions');
    }

    public function test_web_checkout_waits_while_the_store_is_still_collecting_a_failed_renewal(): void
    {
        // Our grace days are over, but Apple keeps retrying: a web plan now could mean paying twice.
        $this->storeSubscription([
            'status' => 'past_due',
            'store' => 'PLAY_STORE',
            'payment_failed_at' => now()->subDays(10),
            'current_period_end' => now()->subDays(10),
        ]);

        $this->sendCheckoutCode()
            ->assertUnprocessable()
            ->assertJsonPath('data.reason', 'store_payment_failed')
            ->assertJsonPath('data.manageUrl', 'https://play.google.com/store/account/subscriptions');
    }

    public function test_web_checkout_opens_once_the_member_cancels_the_failed_store_subscription(): void
    {
        $this->storeSubscription([
            'status' => 'past_due',
            'payment_failed_at' => now()->subDays(10),
            'current_period_end' => now()->subDays(10),
            'cancel_at_period_end' => true,
            'ends_at' => now()->subDays(10),
        ]);

        $this->sendCheckoutCode()->assertOk();
    }

    public function test_a_web_subscription_given_way_to_the_store_cannot_be_turned_back_on(): void
    {
        $this->storeSubscription();
        $web = Subscription::create([
            'user_id' => $this->member->id, 'plan_id' => $this->plan->id, 'platform' => 'stripe',
            'provider_subscription_id' => 'sub_web', 'status' => 'active',
            'current_period_end' => now()->addDays(20), 'cancel_at_period_end' => true, 'ends_at' => now()->addDays(20),
        ]);

        $this->mock(StripeService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('cancelSubscription'));

        $this->actingAs($this->member, 'api')
            ->postJson("/api/subscriptions/{$web->id}/resume")
            ->assertUnprocessable()
            ->assertJsonPath('data.reason', 'store_subscription');

        $this->assertTrue($web->fresh()->cancel_at_period_end);
    }

    public function test_status_tells_the_web_where_a_store_subscription_is_managed(): void
    {
        $this->storeSubscription([
            'status' => 'past_due',
            'payment_failed_at' => now()->subDays(10),
            'current_period_end' => now()->subDays(10),
        ]);

        $this->actingAs($this->member, 'api')
            ->getJson('/api/subscriptions/status')
            ->assertOk()
            ->assertJsonPath('data.isActive', false)
            ->assertJsonPath('data.paymentIssue.platform', 'revenuecat')
            ->assertJsonPath('data.paymentIssue.manageUrl', 'https://apps.apple.com/account/subscriptions');
    }

    public function test_an_app_purchase_is_refused_on_a_real_server_when_revenuecat_is_not_set_up(): void
    {
        config(['revenuecat.api_key' => null, 'revenuecat.project_id' => null]);
        $this->app['env'] = 'production';

        $result = app(RevenueCatService::class)->verifyTransaction((string) $this->member->id, 'any-made-up-id', ['boost_7']);

        $this->assertFalse($result['valid']);
    }

    public function test_an_app_purchase_is_checked_against_the_members_revenuecat_purchases(): void
    {
        config(['revenuecat.api_key' => 'sk_rc_test', 'revenuecat.project_id' => 'proj1', 'revenuecat.base_url' => 'https://api.revenuecat.com']);
        $this->app['env'] = 'production';

        Http::fake([
            'api.revenuecat.com/v2/projects/proj1/customers/*/purchases*' => Http::response([
                'items' => [
                    ['id' => 'purch_1', 'store_purchase_identifier' => '2000000111', 'product_id' => 'prod_boost', 'status' => 'owned', 'environment' => 'production'],
                    ['id' => 'purch_2', 'store_purchase_identifier' => '2000000222', 'product_id' => 'prod_boost', 'status' => 'refunded', 'environment' => 'production'],
                    ['id' => 'purch_3', 'store_purchase_identifier' => '2000000333', 'product_id' => 'prod_boost', 'status' => 'owned', 'environment' => 'sandbox'],
                    ['id' => 'purch_4', 'store_purchase_identifier' => '2000000444', 'product_id' => 'prod_other', 'status' => 'owned', 'environment' => 'production'],
                ],
                'next_page' => null,
            ]),
            'api.revenuecat.com/v2/projects/proj1/products/prod_boost' => Http::response(['id' => 'prod_boost', 'store_identifier' => 'boost_7']),
            'api.revenuecat.com/v2/projects/proj1/products/prod_other' => Http::response(['id' => 'prod_other', 'store_identifier' => 'boost_30']),
        ]);

        $revenueCat = app(RevenueCatService::class);
        $userId = (string) $this->member->id;

        $this->assertTrue($revenueCat->verifyTransaction($userId, '2000000111', ['boost_7', 'boost_7_android'])['valid']);
        $this->assertFalse($revenueCat->verifyTransaction($userId, '2000000222', ['boost_7'])['valid'], 'a refunded purchase');
        $this->assertFalse($revenueCat->verifyTransaction($userId, '2000000333', ['boost_7'])['valid'], 'a sandbox purchase in production');
        $this->assertFalse($revenueCat->verifyTransaction($userId, '2000000444', ['boost_7'])['valid'], 'a purchase of another package');
        $this->assertFalse($revenueCat->verifyTransaction($userId, '2000000999', ['boost_7'])['valid'], 'a purchase this member never made');

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer sk_rc_test')
            && str_contains($request->url(), "/customers/{$userId}/purchases"));
    }

    public function test_a_publication_boost_can_be_bought_in_the_app(): void
    {
        Subscription::create([
            'user_id' => $this->member->id, 'plan_id' => $this->plan->id, 'platform' => 'stripe', 'status' => 'active',
            'current_period_start' => now()->subDay(), 'current_period_end' => now()->addMonth(),
        ]);
        $publication = Publication::factory()->peerReviewed($this->member)->create(['network_type' => 'psychology']);
        $package = BoostPackage::create([
            'name' => 'Publication Week', 'target_entity' => 'publication', 'duration_days' => 7, 'price' => 9.99,
            'status' => 'active', 'revenuecat_store_identifier_ios' => 'pub_boost_7',
        ]);

        $purchase = fn () => $this->actingAs($this->member, 'api')->postJson("/api/publications/{$publication->id}/boost/purchase", [
            'checkout_type' => 'revenuecat',
            'boost_package_id' => $package->id,
            'revenuecat_transaction_id' => 'store_tx_pub_1',
        ]);

        $purchase()->assertCreated()->assertJsonPath('data.publication.is_boosted', true);

        // The same store purchase never activates a second boost.
        $purchase()->assertCreated();
        $this->assertSame(1, AdCampaign::where('revenuecat_transaction_id', 'store_tx_pub_1')->count());
    }

    public function test_a_boost_package_without_store_products_cannot_be_bought_in_the_app(): void
    {
        Subscription::create([
            'user_id' => $this->member->id, 'plan_id' => $this->plan->id, 'platform' => 'stripe', 'status' => 'active',
            'current_period_start' => now()->subDay(), 'current_period_end' => now()->addMonth(),
        ]);
        $publication = Publication::factory()->peerReviewed($this->member)->create(['network_type' => 'psychology']);
        // With no product to compare, any cheaper store purchase could be passed off as this package.
        $package = BoostPackage::create([
            'name' => 'Web Only Month', 'target_entity' => 'product', 'duration_days' => 30, 'price' => 49.99, 'status' => 'active',
        ]);

        $this->actingAs($this->member, 'api')->postJson("/api/publications/{$publication->id}/boost/purchase", [
            'checkout_type' => 'revenuecat',
            'boost_package_id' => $package->id,
            'revenuecat_transaction_id' => 'store_tx_cheap',
        ])->assertUnprocessable()->assertJsonValidationErrors('boost_package_id');

        $this->assertDatabaseCount('ad_campaigns', 0);
    }
}
