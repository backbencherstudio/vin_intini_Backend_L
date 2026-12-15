<?php

namespace Tests\Feature\Billing;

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
use App\Services\Advertising\FairPlayAdRotationService;
use App\Services\Advertising\ProductBoostProjection;
use App\Services\Billing\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Stripe\Customer;
use Stripe\Event;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;
use Tests\TestCase;

/**
 * Paying for boosts: one store purchase activates one boost whichever of its ids the app sends,
 * a boost bought while another runs is queued behind it (so a refund or pause of the first one
 * never leaves its days boosted for free), and a publication boost that needs 3D Secure hands the
 * browser the client secret under the same name as a product boost.
 */
class BoostBillingTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private Industry $industry;

    private IndustryProduct $product;

    private BoostPackage $package;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Notification::fake();

        $this->member = User::factory()->create(['is_verified' => true]);
        $this->member->assignRole(Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']));
        UserProfile::create(['user_id' => $this->member->id]);

        $this->industry = Industry::create([
            'created_by' => $this->member->id,
            'name' => 'Queue Labs',
            'slug' => 'queue-labs',
            'industry' => 'biotechnology',
        ]);

        Subscription::create([
            'user_id' => $this->member->id,
            'plan_id' => Plan::create([
                'name' => 'Industry Pro Monthly', 'plan_type' => PlanType::INDUSTRY->value, 'billing_rate' => 19.99,
                'billing_cycle' => 'monthly', 'features' => ['product_advertisement'], 'status' => 'active',
            ])->id,
            'status' => 'active',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
        ]);

        $section = IndustrySections::create(['name' => 'Therapeutics', 'industry_type' => 'biotechnology', 'network_type' => 'neuroscience']);
        $category = IndustryCategory::create(['section_id' => $section->id, 'category_name' => 'Nootropics']);

        $this->product = IndustryProduct::create([
            'industry_id' => $this->industry->id,
            'creator_id' => $this->member->id,
            'section_id' => $section->id,
            'category_id' => $category->id,
            'network_type' => 'neuroscience',
            'industry_type' => 'biotechnology',
            'product_name' => 'Queue Formula',
            'slug' => 'queue-formula',
            'description' => 'Queue Formula description',
            'status' => 'active',
            'is_boosted' => false,
        ]);

        $this->package = BoostPackage::create([
            'name' => '7-Day Surge',
            'target_entity' => 'product',
            'duration_days' => 7,
            'price' => 19.99,
            'priority_weight' => 2,
            'status' => 'active',
            'revenuecat_store_identifier_ios' => 'boost_7',
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function runningBoost(array $overrides = []): AdCampaign
    {
        return AdCampaign::create(array_merge([
            'boostable_type' => IndustryProduct::class,
            'boostable_id' => $this->product->id,
            'user_id' => $this->member->id,
            'industry_id' => $this->industry->id,
            'boost_package_id' => $this->package->id,
            'ad_type' => 'product',
            'network_type' => 'neuroscience',
            'placements' => ['product_feed', 'newsfeed'],
            'amount_paid' => 19.99,
            'currency' => 'USD',
            'duration_days' => 7,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(6),
            'status' => AdCampaignStatus::ACTIVE,
            'stripe_payment_intent_id' => 'pi_first_boost',
            'payment_platform' => 'stripe',
        ], $overrides));
    }

    private function buyInTheApp(string $transactionId): void
    {
        $this->actingAs($this->member, 'api')
            ->postJson("/api/industry/products/{$this->product->id}/boost/purchase", [
                'checkout_type' => 'revenuecat',
                'boost_package_id' => $this->package->id,
                'revenuecat_transaction_id' => $transactionId,
            ])
            ->assertCreated();
    }

    public function test_one_store_purchase_activates_one_boost_whichever_of_its_ids_the_app_sends(): void
    {
        config(['revenuecat.api_key' => 'sk_rc_test', 'revenuecat.project_id' => 'proj1', 'revenuecat.base_url' => 'https://api.revenuecat.com']);

        Http::fake([
            'api.revenuecat.com/v2/projects/proj1/customers/*/purchases*' => Http::response([
                'items' => [
                    ['id' => 'purch_abc', 'store_purchase_identifier' => '2000000777', 'product_id' => 'prod_boost', 'status' => 'owned', 'environment' => 'production'],
                ],
                'next_page' => null,
            ]),
            'api.revenuecat.com/v2/projects/proj1/products/prod_boost' => Http::response(['id' => 'prod_boost', 'store_identifier' => 'boost_7']),
        ]);

        // First with RevenueCat's own id, then with the App Store transaction id of the same purchase.
        $this->buyInTheApp('purch_abc');
        $this->buyInTheApp('2000000777');

        $this->assertSame(1, AdCampaign::where('boostable_id', $this->product->id)->count());
        // Kept under the store id: that is the id a store refund arrives with.
        $this->assertDatabaseHas('ad_campaigns', ['revenuecat_transaction_id' => '2000000777']);
        $this->assertSame(1, Transaction::whereNotNull('ad_campaign_id')->count());
        $this->assertDatabaseHas('transactions', ['provider_transaction_id' => '2000000777', 'status' => 'succeeded']);
    }

    public function test_a_boost_bought_while_another_runs_is_queued_behind_it(): void
    {
        $first = $this->runningBoost();
        ProductBoostProjection::projectFor($this->product);

        $this->buyInTheApp('store_tx_queued');

        $queued = AdCampaign::where('revenuecat_transaction_id', 'store_tx_queued')->firstOrFail();
        $this->assertSame($first->ends_at->getTimestamp(), $queued->starts_at->getTimestamp());
        $this->assertSame($first->ends_at->copy()->addDays(7)->getTimestamp(), $queued->ends_at->getTimestamp());

        // The product feed shows one unbroken boost until the queued one ends.
        $product = $this->product->fresh();
        $this->assertTrue($product->is_boosted);
        $this->assertSame($queued->ends_at->getTimestamp(), $product->boost_expires_at->getTimestamp());

        // The newsfeed shows only the boost that has started.
        $resolve = fn (array $exclude) => app(FairPlayAdRotationService::class)->resolveAdForFeed(
            adType: 'product', placement: 'newsfeed', excludeCampaignIds: $exclude, bypassFrequencyCapping: true,
        );
        $this->assertSame($first->id, $resolve([])?->id);
        // Excluding a seen ad is only a preference: with the queued boost not yet a candidate,
        // the running one is still the only ad to show.
        $this->assertSame($first->id, $resolve([$first->id])?->id);
    }

    public function test_refunding_a_boost_moves_the_boost_queued_behind_it_into_the_refunded_days(): void
    {
        $first = $this->runningBoost();
        $queued = $this->runningBoost([
            'starts_at' => $first->ends_at,
            'ends_at' => $first->ends_at->copy()->addDays(7),
            'stripe_payment_intent_id' => 'pi_second_boost',
        ]);
        ProductBoostProjection::projectFor($this->product);

        Transaction::create([
            'provider_transaction_id' => 'pi_first_boost', 'user_id' => $this->member->id, 'ad_campaign_id' => $first->id,
            'amount' => 19.99, 'currency' => 'usd', 'status' => 'succeeded', 'paid_at' => now()->subDay(),
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('constructEvent')->once()->andReturn(Event::constructFrom([
                'id' => 'evt_first_boost_refund',
                'type' => 'charge.refunded',
                'data' => ['object' => ['id' => 'ch_first', 'payment_intent' => 'pi_first_boost', 'amount' => 1999, 'amount_refunded' => 1999, 'currency' => 'usd']],
            ]));
        });

        $this->postJson('/api/webhooks/stripe', [], ['Stripe-Signature' => 't=1,v1=test'])->assertOk();

        $this->assertSame(AdCampaignStatus::CANCELLED, $first->fresh()->status);

        // The second boost starts now and still runs its full 7 days; the refunded days are not boosted on top.
        $queued->refresh();
        $this->assertEqualsWithDelta(now()->getTimestamp(), $queued->starts_at->getTimestamp(), 5);
        $this->assertEqualsWithDelta(now()->addDays(7)->getTimestamp(), $queued->ends_at->getTimestamp(), 5);

        $product = $this->product->fresh();
        $this->assertTrue($product->is_boosted);
        $this->assertSame($queued->ends_at->getTimestamp(), $product->boost_expires_at->getTimestamp());
    }

    public function test_a_publication_boost_needing_3d_secure_returns_the_client_secret_like_a_product_boost(): void
    {
        $publication = Publication::factory()->peerReviewed($this->member)->create(['network_type' => 'psychology']);
        Otp::create(['user_id' => $this->member->id, 'type' => OtpType::BOOST->value, 'otp' => '1234', 'expires_at' => now()->addMinutes(3)]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getOrCreateCustomer')->once()->andReturn(Customer::constructFrom(['id' => 'cus_pub_3ds']));
            $mock->shouldReceive('attachPaymentMethod')->once()->andReturn(PaymentMethod::constructFrom(['id' => 'pm_3ds']));
            $mock->shouldReceive('createPaymentIntent')->once()->andReturn(PaymentIntent::constructFrom([
                'id' => 'pi_pub_3ds_secret',
                'status' => 'requires_action',
                'client_secret' => 'pi_pub_3ds_secret_abc',
            ]));
        });

        $this->actingAs($this->member, 'api')
            ->postJson("/api/publications/{$publication->id}/boost/purchase", [
                'checkout_type' => 'stripe',
                'boost_package_id' => $this->package->id,
                'payment_method' => 'pm_3ds',
                'otp' => '1234',
            ])
            ->assertOk()
            ->assertJsonPath('data.requires_action', true)
            ->assertJsonPath('data.payment_intent_client_secret', 'pi_pub_3ds_secret_abc')
            ->assertJsonPath('data.client_secret', 'pi_pub_3ds_secret_abc');
    }
}
