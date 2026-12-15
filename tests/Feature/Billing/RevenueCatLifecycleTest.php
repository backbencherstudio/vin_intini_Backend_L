<?php

namespace Tests\Feature\Billing;

use App\Enums\AdCampaignStatus;
use App\Models\AdCampaign;
use App\Models\Industry;
use App\Models\IndustryCategory;
use App\Models\IndustryProduct;
use App\Models\IndustrySections;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\SubscriptionUpdateNotification;
use App\Services\Billing\StripeService;
use App\Services\Billing\SubscriptionNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * How App Store and Google Play subscription events, as RevenueCat sends them, change a member's
 * plan: refunds, failed renewals and the store's grace period, pauses, plan changes, one-time
 * purchases, and a member who also has a web subscription.
 *
 * @see https://www.revenuecat.com/docs/integrations/webhooks/event-types-and-fields
 */
class RevenueCatLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private Plan $premium;

    private Plan $industry;

    protected function setUp(): void
    {
        parent::setUp();

        config(['revenuecat.webhook_secret' => 'test_secret', 'queue.default' => 'sync']);
        Notification::fake();

        $this->member = User::factory()->create(['email' => 'store-member@example.com']);
        $this->premium = Plan::create([
            'name' => 'Premium Monthly', 'plan_type' => 'premium', 'billing_rate' => 4.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['job_applications'],
            'revenuecat_store_identifier_ios' => 'premium_monthly',
        ]);
        $this->industry = Plan::create([
            'name' => 'Industry Pro Monthly', 'plan_type' => 'industry', 'billing_rate' => 19.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['product_advertisement'],
            'revenuecat_store_identifier_ios' => 'industry_monthly',
        ]);
    }

    private function postWebhook(array $event): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer test_secret'])
            ->postJson('/api/webhooks/revenuecat', ['event' => $event]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function event(string $type, array $overrides = []): array
    {
        return array_merge([
            'id' => 'evt_'.uniqid(),
            'type' => $type,
            'app_user_id' => (string) $this->member->id,
            'product_id' => 'premium_monthly',
            'store' => 'APP_STORE',
            'environment' => 'PRODUCTION',
            'transaction_id' => 'tx_1',
            'original_transaction_id' => 'orig_1',
            'price' => 4.99,
            'currency' => 'USD',
            'purchased_at_ms' => now()->subMinute()->getTimestampMs(),
            'expiration_at_ms' => now()->addMonth()->getTimestampMs(),
            'event_timestamp_ms' => now()->getTimestampMs(),
        ], $overrides);
    }

    private function storeSubscription(array $overrides = []): Subscription
    {
        return Subscription::create(array_merge([
            'user_id' => $this->member->id,
            'plan_id' => $this->premium->id,
            'platform' => 'revenuecat',
            'provider_subscription_id' => 'orig_1',
            'provider_customer_id' => (string) $this->member->id,
            'product_id' => 'premium_monthly',
            'store' => 'APP_STORE',
            'status' => 'active',
            'current_period_start' => now()->subDays(5),
            'current_period_end' => now()->addDays(25),
        ], $overrides));
    }

    public function test_a_store_refund_ends_the_plan_now_and_marks_the_payment_refunded(): void
    {
        $subscription = $this->storeSubscription();
        $payment = Transaction::create([
            'provider_transaction_id' => 'tx_1', 'user_id' => $this->member->id, 'plan_id' => $this->premium->id,
            'subscription_id' => $subscription->id, 'amount' => 4.99, 'currency' => 'usd', 'status' => 'succeeded', 'paid_at' => now()->subDays(5),
        ]);

        // RevenueCat sends a refund as a cancellation by customer support, with the access already ended.
        $this->postWebhook($this->event('CANCELLATION', [
            'cancel_reason' => 'CUSTOMER_SUPPORT',
            'price' => -4.99,
            'expiration_at_ms' => now()->subMinute()->getTimestampMs(),
        ]))->assertOk();

        $this->assertSame('canceled', $subscription->fresh()->status);
        $this->assertFalse($this->member->fresh()->hasActiveSubscription());
        $this->assertSame('refunded', $payment->fresh()->status);
        Notification::assertSentTo($this->member, SubscriptionUpdateNotification::class, fn ($notification): bool => $notification->event === SubscriptionUpdateNotification::REFUNDED);
        Notification::assertSentTo($this->member, SubscriptionUpdateNotification::class, fn ($notification): bool => $notification->event === SubscriptionUpdateNotification::ENDED
            && $notification->context['reason'] === SubscriptionUpdateNotification::ENDED_REFUNDED);
    }

    public function test_a_refund_that_leaves_access_until_a_later_date_ends_the_plan_then(): void
    {
        $subscription = $this->storeSubscription();
        $endsAt = now()->addDays(10)->startOfSecond();

        $this->postWebhook($this->event('CANCELLATION', [
            'cancel_reason' => 'CUSTOMER_SUPPORT',
            'expiration_at_ms' => $endsAt->getTimestampMs(),
        ]))->assertOk();

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertTrue($subscription->cancel_at_period_end);
        $this->assertTrue($subscription->ends_at->equalTo($endsAt));
        $this->assertTrue($this->member->fresh()->hasActiveSubscription());
    }

    public function test_a_failed_renewal_keeps_the_plan_through_the_store_grace_period(): void
    {
        $subscription = $this->storeSubscription(['current_period_end' => now()->subHour()]);
        $graceEnds = now()->addDays(16)->startOfSecond();

        // A failed renewal arrives both as a cancellation (billing error) and as a billing issue.
        $this->postWebhook($this->event('CANCELLATION', [
            'cancel_reason' => 'BILLING_ERROR',
            'expiration_at_ms' => now()->subHour()->getTimestampMs(),
        ]))->assertOk();
        $this->postWebhook($this->event('BILLING_ISSUE', [
            'grace_period_expiration_at_ms' => $graceEnds->getTimestampMs(),
        ]))->assertOk();

        $subscription->refresh();
        $this->assertSame('past_due', $subscription->status);
        $this->assertNull($subscription->ends_at);
        $this->assertFalse($subscription->cancel_at_period_end);
        $this->assertTrue($subscription->graceEndsAt()->equalTo($graceEnds));

        // Our own grace is 3 days; the app keeps the plan for the store's 16, and so does the website.
        $this->travel(10)->days();
        $this->assertTrue($this->member->fresh()->hasActiveSubscription());

        $this->travel(7)->days();
        $this->assertFalse($this->member->fresh()->hasActiveSubscription());
    }

    public function test_a_collected_renewal_clears_the_payment_problem(): void
    {
        $subscription = $this->storeSubscription([
            'status' => 'past_due',
            'payment_failed_at' => now()->subDay(),
            'store_grace_ends_at' => now()->addDays(5),
        ]);

        $this->postWebhook($this->event('RENEWAL', ['transaction_id' => 'tx_2']))->assertOk();

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertNull($subscription->payment_failed_at);
        $this->assertNull($subscription->store_grace_ends_at);
    }

    public function test_a_scheduled_pause_keeps_the_plan_until_the_pause_starts(): void
    {
        $subscription = $this->storeSubscription(['store' => 'PLAY_STORE']);

        $this->postWebhook($this->event('SUBSCRIPTION_PAUSED', ['store' => 'PLAY_STORE', 'auto_resume_at_ms' => now()->addMonths(2)->getTimestampMs()]))->assertOk();

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertTrue($this->member->fresh()->hasActiveSubscription());

        $this->postWebhook($this->event('EXPIRATION', [
            'store' => 'PLAY_STORE',
            'expiration_reason' => 'SUBSCRIPTION_PAUSED',
            'expiration_at_ms' => now()->getTimestampMs(),
        ]))->assertOk();

        $this->assertSame('paused', $subscription->fresh()->status);
        $this->assertFalse($this->member->fresh()->hasActiveSubscription());
        Notification::assertNotSentTo($this->member, SubscriptionUpdateNotification::class, fn ($notification): bool => $notification->event === SubscriptionUpdateNotification::ENDED);
    }

    public function test_a_plan_change_takes_effect_with_the_renewal_not_the_announcement(): void
    {
        $subscription = $this->storeSubscription();

        // PRODUCT_CHANGE names the old product; the new one only applies once the store renews into it.
        $this->postWebhook($this->event('PRODUCT_CHANGE', ['new_product_id' => 'industry_monthly']))->assertOk();
        $this->assertSame($this->premium->id, $subscription->fresh()->plan_id);

        $this->postWebhook($this->event('RENEWAL', ['product_id' => 'industry_monthly', 'transaction_id' => 'tx_upgrade']))->assertOk();
        $this->assertSame($this->industry->id, $subscription->fresh()->plan_id);
    }

    public function test_a_boost_bought_in_the_app_does_not_become_a_subscription(): void
    {
        $this->postWebhook($this->event('NON_RENEWING_PURCHASE', [
            'product_id' => 'boost_7_days',
            'transaction_id' => 'boost_tx',
            'original_transaction_id' => 'boost_tx',
            'expiration_at_ms' => null,
        ]))->assertOk();

        $this->assertDatabaseCount('subscriptions', 0);
        $this->assertFalse($this->member->fresh()->hasActiveSubscription());
    }

    public function test_a_refunded_app_boost_stops_showing(): void
    {
        $industry = Industry::create(['created_by' => $this->member->id, 'name' => 'Store Labs', 'slug' => 'store-labs', 'industry' => 'biotechnology']);
        $section = IndustrySections::create(['name' => 'Therapeutics', 'industry_type' => 'biotechnology', 'network_type' => 'neuroscience']);
        $category = IndustryCategory::create(['section_id' => $section->id, 'category_name' => 'Nootropics']);
        $product = IndustryProduct::create([
            'industry_id' => $industry->id, 'creator_id' => $this->member->id, 'section_id' => $section->id, 'category_id' => $category->id,
            'network_type' => 'neuroscience', 'industry_type' => 'biotechnology', 'product_name' => 'Focus Formula',
            'description' => 'Focus Formula description', 'slug' => 'focus-formula', 'status' => 'active',
            'is_boosted' => true, 'boost_expires_at' => now()->addDays(6),
        ]);
        $campaign = AdCampaign::create([
            'boostable_type' => IndustryProduct::class, 'boostable_id' => $product->id, 'user_id' => $this->member->id,
            'ad_type' => 'product', 'amount_paid' => 9.99, 'currency' => 'USD', 'duration_days' => 7,
            'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(6), 'status' => AdCampaignStatus::ACTIVE,
            'revenuecat_transaction_id' => 'boost_tx', 'payment_platform' => 'revenuecat',
        ]);
        Transaction::create([
            'provider_transaction_id' => 'boost_tx', 'user_id' => $this->member->id, 'ad_campaign_id' => $campaign->id,
            'amount' => 9.99, 'currency' => 'usd', 'status' => 'succeeded', 'paid_at' => now()->subDay(),
        ]);

        $this->postWebhook($this->event('CANCELLATION', [
            'cancel_reason' => 'CUSTOMER_SUPPORT',
            'product_id' => 'boost_7_days',
            'transaction_id' => 'boost_tx',
            'original_transaction_id' => 'boost_tx',
        ]))->assertOk();

        $this->assertSame(AdCampaignStatus::CANCELLED, $campaign->fresh()->status);
        $this->assertFalse((bool) $product->fresh()->is_boosted);
        $this->assertDatabaseHas('transactions', ['provider_transaction_id' => 'boost_tx', 'status' => 'refunded']);
    }

    public function test_a_purchase_made_before_signing_in_is_matched_through_the_aliases(): void
    {
        $this->postWebhook($this->event('INITIAL_PURCHASE', [
            'app_user_id' => '$RCAnonymousID:8f2c',
            'original_app_user_id' => '$RCAnonymousID:8f2c',
            'aliases' => ['$RCAnonymousID:8f2c', (string) $this->member->id],
        ]))->assertOk();

        $this->assertDatabaseHas('subscriptions', ['user_id' => $this->member->id, 'platform' => 'revenuecat', 'status' => 'active']);
    }

    public function test_an_extension_moves_the_end_of_the_period(): void
    {
        $subscription = $this->storeSubscription();
        $newEnd = now()->addDays(40)->startOfSecond();

        $this->postWebhook($this->event('SUBSCRIPTION_EXTENDED', ['expiration_at_ms' => $newEnd->getTimestampMs()]))->assertOk();

        $this->assertTrue($subscription->fresh()->current_period_end->equalTo($newEnd));
    }

    public function test_a_store_purchase_ends_a_web_subscription_whose_renewal_is_unpaid(): void
    {
        $web = Subscription::create([
            'user_id' => $this->member->id, 'plan_id' => $this->premium->id, 'platform' => 'stripe',
            'provider_subscription_id' => 'sub_unpaid', 'status' => 'past_due', 'payment_failed_at' => now()->subDays(4),
            'current_period_end' => now()->subDays(4),
        ]);

        // Otherwise Stripe would keep retrying the old card next to the store subscription.
        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('endUnpaidSubscription')->once()->with('sub_unpaid');
            $mock->shouldNotReceive('cancelSubscription');
        });

        $this->postWebhook($this->event('INITIAL_PURCHASE'))->assertOk();

        $this->assertSame('canceled', $web->fresh()->status);
        Notification::assertSentTo($this->member, SubscriptionUpdateNotification::class, fn ($notification): bool => $notification->subscription->is($web)
            && $notification->context['reason'] === SubscriptionUpdateNotification::ENDED_REPLACED_BY_STORE);
    }

    public function test_a_member_who_subscribes_again_in_the_store_gets_a_welcome_again(): void
    {
        // Subscribed two days ago (and was welcomed), then the subscription was refunded and ended.
        $subscription = $this->storeSubscription([
            'status' => 'expired',
            'current_period_start' => now()->subDays(2),
            'current_period_end' => now()->addMonth(),
            'ends_at' => now()->subDay(),
        ]);
        app(SubscriptionNotifier::class)->started($subscription->fresh(['plan', 'user']));
        Notification::assertSentTo($this->member, SubscriptionUpdateNotification::class);
        Notification::fake();

        // The App Store keeps the original transaction id when a lapsed member subscribes again.
        $this->postWebhook($this->event('INITIAL_PURCHASE', ['transaction_id' => 'tx_back']))->assertOk();

        $this->assertSame('active', $subscription->fresh()->status);
        Notification::assertSentTo($this->member, SubscriptionUpdateNotification::class, fn ($notification): bool => $notification->event === SubscriptionUpdateNotification::STARTED);
    }

    public function test_a_purchase_event_retried_after_the_refund_does_not_open_the_plan_again(): void
    {
        $subscription = $this->storeSubscription();
        $payment = Transaction::create([
            'provider_transaction_id' => 'tx_1', 'user_id' => $this->member->id, 'plan_id' => $this->premium->id,
            'subscription_id' => $subscription->id, 'amount' => 4.99, 'currency' => 'usd', 'status' => 'succeeded', 'paid_at' => now()->subDays(5),
        ]);

        $this->postWebhook($this->event('CANCELLATION', [
            'cancel_reason' => 'CUSTOMER_SUPPORT',
            'expiration_at_ms' => now()->subMinute()->getTimestampMs(),
        ]))->assertOk();
        $this->assertSame('canceled', $subscription->fresh()->status);

        // The first delivery of the purchase failed; RevenueCat retries it after the refund.
        $this->postWebhook($this->event('INITIAL_PURCHASE', [
            'event_timestamp_ms' => now()->subHour()->getTimestampMs(),
        ]))->assertOk();

        $this->assertSame('canceled', $subscription->fresh()->status);
        $this->assertFalse($this->member->fresh()->hasActiveSubscription());
        $this->assertSame('refunded', $payment->fresh()->status);
    }

    public function test_an_older_event_does_not_undo_a_newer_one(): void
    {
        $subscription = $this->storeSubscription();

        // Auto-renew turned off, then on again a minute later; the "off" event is delivered last.
        $this->postWebhook($this->event('UNCANCELLATION', ['event_timestamp_ms' => now()->getTimestampMs()]))->assertOk();
        $this->postWebhook($this->event('CANCELLATION', [
            'cancel_reason' => 'UNSUBSCRIBE',
            'event_timestamp_ms' => now()->subMinute()->getTimestampMs(),
        ]))->assertOk();

        $subscription->refresh();
        $this->assertFalse($subscription->cancel_at_period_end);
        $this->assertNull($subscription->ends_at);
    }

    public function test_a_member_who_subscribes_again_after_the_plan_expired_gets_it_back(): void
    {
        $subscription = $this->storeSubscription([
            'status' => 'expired',
            'current_period_end' => now()->subDays(3),
            'ends_at' => now()->subDays(3),
            'store_event_at' => now()->subDays(3),
        ]);

        $this->postWebhook($this->event('RENEWAL', ['transaction_id' => 'tx_again']))->assertOk();

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertTrue($this->member->fresh()->hasActiveSubscription());
    }
}
