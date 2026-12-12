<?php

namespace Tests\Feature\Billing;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserProfile;
use App\Notifications\AdminBillingAlertNotification;
use App\Notifications\SubscriptionUpdateNotification;
use App\Services\Billing\BillingWebhookService;
use App\Services\Billing\RevenueCatService;
use App\Services\Billing\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Stripe\Event;
use Stripe\Invoice;
use Stripe\PaymentIntent;
use Tests\TestCase;

class SubscriptionNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private User $admin;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->member = User::factory()->create(['first_name' => 'Jane', 'last_name' => 'Member', 'is_verified' => true]);
        $this->member->assignRole(Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']));
        UserProfile::create(['user_id' => $this->member->id]);

        $this->admin = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Admin']);
        $this->admin->assignRole(Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']));

        $this->plan = Plan::create([
            'name' => 'Premium', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles'],
            'stripe_product_id' => 'prod_1', 'stripe_price_id' => 'price_1',
        ]);

        config(['revenuecat.webhook_secret' => 'test_secret']);
        Notification::fake();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function subscription(array $attributes = []): Subscription
    {
        return Subscription::create(array_merge([
            'user_id' => $this->member->id,
            'plan_id' => $this->plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_1',
            'provider_customer_id' => 'cus_1',
            'status' => 'active',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addDays(29),
        ], $attributes));
    }

    private function stripeEvent(string $type, array $object, ?callable $expect = null): void
    {
        $event = Event::constructFrom(['id' => 'evt_'.uniqid(), 'type' => $type, 'data' => ['object' => $object]]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($event, $expect): void {
            if ($expect !== null) {
                $expect($mock);
            }
            $mock->shouldReceive('constructEvent')->andReturn($event);
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('retrievePaymentIntent')->andReturnUsing(fn (string $id): PaymentIntent => PaymentIntent::constructFrom([
                'id' => $id,
                'payment_method' => ['card' => ['brand' => 'visa', 'last4' => '4242']],
            ]));
        });

        $this->postJson('/api/webhooks/stripe', [], ['Stripe-Signature' => 't=1,v1=test'])->assertOk();
    }

    private function paidInvoice(string $id, string $billingReason): array
    {
        return [
            'id' => $id,
            'subscription' => 'sub_1',
            'payment_intent' => 'pi_'.$id,
            'billing_reason' => $billingReason,
            'amount_paid' => 999,
            'currency' => 'usd',
            'status_transitions' => ['paid_at' => now()->timestamp],
            'lines' => ['data' => [['period' => ['start' => now()->timestamp, 'end' => now()->addMonth()->timestamp]]]],
        ];
    }

    private function assertMemberGot(string $event, ?callable $check = null): void
    {
        Notification::assertSentTo($this->member, SubscriptionUpdateNotification::class, function (SubscriptionUpdateNotification $n) use ($event, $check): bool {
            return $n->event === $event && ($check === null || $check($n));
        });
    }

    private function assertAdminsGot(string $billingEvent): void
    {
        Notification::assertSentTo($this->admin, AdminBillingAlertNotification::class, fn (AdminBillingAlertNotification $n): bool => $n->event === $billingEvent);
    }

    public function test_first_payment_welcomes_the_member_and_alerts_admins_once(): void
    {
        $this->subscription(['status' => 'incomplete']);

        $this->stripeEvent('invoice.paid', $this->paidInvoice('in_first', 'subscription_create'));
        // Stripe retries the same event.
        $this->stripeEvent('invoice.paid', $this->paidInvoice('in_first', 'subscription_create'));

        $this->assertMemberGot(SubscriptionUpdateNotification::STARTED);
        Notification::assertSentToTimes($this->member, SubscriptionUpdateNotification::class, 1);
        $this->assertAdminsGot('subscription_started');
        Notification::assertSentToTimes($this->admin, AdminBillingAlertNotification::class, 1);
        // Members never get admin alerts.
        Notification::assertNotSentTo($this->member, AdminBillingAlertNotification::class);
    }

    public function test_renewal_sends_the_member_a_receipt_and_does_not_interrupt_admins(): void
    {
        $this->subscription();

        $this->stripeEvent('invoice.paid', $this->paidInvoice('in_cycle', 'subscription_cycle'));

        $this->assertMemberGot(SubscriptionUpdateNotification::RENEWED, fn ($n): bool => $n->transaction?->provider_invoice_id === 'in_cycle');
        Notification::assertNotSentTo($this->admin, AdminBillingAlertNotification::class);
    }

    public function test_member_cancel_confirms_to_the_member_and_alerts_admins(): void
    {
        $subscription = $this->subscription();
        $this->mock(StripeService::class, fn (MockInterface $mock) => $mock->shouldReceive('cancelSubscription')->once());

        $this->actingAs($this->member, 'api')->postJson("/api/subscriptions/{$subscription->id}/cancel")->assertOk();

        $this->assertMemberGot(SubscriptionUpdateNotification::CANCELLATION_SCHEDULED, fn ($n): bool => $n->context['by'] === SubscriptionUpdateNotification::BY_MEMBER);
        $this->assertAdminsGot('subscription_canceled');
    }

    public function test_member_resume_confirms_and_alerts_admins(): void
    {
        $subscription = $this->subscription(['cancel_at_period_end' => true, 'canceled_at' => now(), 'ends_at' => now()->addDays(29)]);
        $this->mock(StripeService::class, fn (MockInterface $mock) => $mock->shouldReceive('cancelSubscription')->once()->with('sub_1', false));

        $this->actingAs($this->member, 'api')->postJson("/api/subscriptions/{$subscription->id}/resume")->assertOk();

        $this->assertMemberGot(SubscriptionUpdateNotification::RESUMED);
        $this->assertAdminsGot('subscription_resumed');
    }

    public function test_admin_cancel_tells_the_member_who_canceled_without_alerting_admins(): void
    {
        $subscription = $this->subscription();
        $this->mock(StripeService::class, fn (MockInterface $mock) => $mock->shouldReceive('cancelSubscription')->once());

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/subscriptions/{$subscription->id}/cancel")->assertOk();

        $this->assertMemberGot(SubscriptionUpdateNotification::CANCELLATION_SCHEDULED, fn ($n): bool => $n->context['by'] === SubscriptionUpdateNotification::BY_ADMIN);
        Notification::assertNotSentTo($this->admin, AdminBillingAlertNotification::class);
    }

    public function test_admin_cancel_now_tells_the_member_it_ended_and_the_late_webhook_does_not_repeat_it(): void
    {
        $subscription = $this->subscription(['status' => 'past_due']);
        $this->mock(StripeService::class, fn (MockInterface $mock) => $mock->shouldReceive('cancelSubscriptionNow')->once());

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/subscriptions/{$subscription->id}/cancel")->assertOk();
        $this->stripeEvent('customer.subscription.deleted', ['id' => 'sub_1', 'ended_at' => now()->timestamp]);

        $this->assertMemberGot(SubscriptionUpdateNotification::ENDED, fn ($n): bool => $n->context['reason'] === SubscriptionUpdateNotification::ENDED_BY_ADMIN);
        Notification::assertSentToTimes($this->member, SubscriptionUpdateNotification::class, 1);
    }

    public function test_failed_renewal_warns_the_member_and_alerts_admins(): void
    {
        $this->subscription();

        $this->stripeEvent('invoice.payment_failed', [
            'id' => 'in_fail', 'subscription' => 'sub_1', 'payment_intent' => 'pi_fail',
            'billing_reason' => 'subscription_cycle', 'amount_due' => 999, 'currency' => 'usd',
        ]);

        $this->assertMemberGot(SubscriptionUpdateNotification::PAYMENT_FAILED);
        $this->assertAdminsGot('payment_failed');
    }

    public function test_subscription_that_ran_out_tells_the_member_it_ended(): void
    {
        $this->subscription(['cancel_at_period_end' => true]);

        $this->stripeEvent('customer.subscription.deleted', ['id' => 'sub_1', 'ended_at' => now()->timestamp]);

        $this->assertMemberGot(SubscriptionUpdateNotification::ENDED, fn ($n): bool => $n->context['reason'] === SubscriptionUpdateNotification::ENDED_PERIOD_OVER);
        $this->assertAdminsGot('subscription_ended');
    }

    public function test_refund_tells_the_member_and_admins(): void
    {
        $subscription = $this->subscription();
        Transaction::create([
            'provider_transaction_id' => 'pi_paid', 'user_id' => $this->member->id, 'plan_id' => $this->plan->id,
            'subscription_id' => $subscription->id, 'amount' => 9.99, 'currency' => 'usd', 'status' => 'succeeded', 'paid_at' => now(),
        ]);

        $this->stripeEvent(
            'charge.refunded',
            ['payment_intent' => 'pi_paid', 'amount' => 999, 'amount_refunded' => 999, 'currency' => 'usd'],
            fn (MockInterface $mock) => $mock->shouldReceive('cancelSubscriptionNow')->once()->with('sub_1'),
        );

        // A full refund ends the paid plan now; the account stays, on Basic.
        $this->assertSame('canceled', $subscription->fresh()->status);
        $this->assertFalse($this->member->fresh()->hasActiveSubscription());
        $this->assertMemberGot(SubscriptionUpdateNotification::REFUNDED, fn (SubscriptionUpdateNotification $n): bool => str_contains(implode(' ', $n->content()['paragraphs']), 'back on the free Basic plan'));
        $this->assertAdminsGot('payment_refunded');
    }

    public function test_a_partial_refund_keeps_the_plan(): void
    {
        $subscription = $this->subscription();
        Transaction::create([
            'provider_transaction_id' => 'pi_paid', 'user_id' => $this->member->id, 'plan_id' => $this->plan->id,
            'subscription_id' => $subscription->id, 'amount' => 9.99, 'currency' => 'usd', 'status' => 'succeeded', 'paid_at' => now(),
        ]);

        $this->stripeEvent(
            'charge.refunded',
            ['payment_intent' => 'pi_paid', 'amount' => 999, 'amount_refunded' => 300, 'currency' => 'usd'],
            fn (MockInterface $mock) => $mock->shouldNotReceive('cancelSubscriptionNow'),
        );

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertTrue($this->member->fresh()->hasActiveSubscription());
    }

    public function test_refunding_an_older_period_keeps_the_current_one(): void
    {
        $subscription = $this->subscription();
        Transaction::create([
            'provider_transaction_id' => 'pi_old', 'user_id' => $this->member->id, 'plan_id' => $this->plan->id,
            'subscription_id' => $subscription->id, 'amount' => 9.99, 'currency' => 'usd', 'status' => 'succeeded',
            'paid_at' => now()->subMonth(), 'period_start' => now()->subMonth(), 'period_end' => now()->subDay(),
        ]);

        $this->stripeEvent(
            'charge.refunded',
            ['payment_intent' => 'pi_old', 'amount' => 999, 'amount_refunded' => 999, 'currency' => 'usd'],
            fn (MockInterface $mock) => $mock->shouldNotReceive('cancelSubscriptionNow'),
        );

        $this->assertSame('active', $subscription->fresh()->status);
    }

    public function test_recording_an_old_invoice_after_the_fact_notifies_no_one(): void
    {
        $this->subscription();
        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrievePaymentIntent')->andReturn(PaymentIntent::constructFrom(['id' => 'pi_in_old']));
        });

        app(BillingWebhookService::class)->handleInvoicePaid(
            Invoice::constructFrom($this->paidInvoice('in_old', 'subscription_cycle')),
            syncSubscription: false,
        );

        Notification::assertNothingSent();
    }

    public function test_a_subscription_that_started_long_ago_is_not_announced(): void
    {
        $this->subscription(['status' => 'incomplete', 'current_period_start' => now()->subMonths(2)]);

        // A webhook replayed (or recovered) weeks after the payment.
        $this->stripeEvent('invoice.paid', array_merge($this->paidInvoice('in_ancient', 'subscription_create'), [
            'status_transitions' => ['paid_at' => now()->subMonths(2)->timestamp],
        ]));

        Notification::assertNotSentTo($this->member, SubscriptionUpdateNotification::class);
    }

    public function test_member_cannot_cancel_a_store_subscription_here_and_keeps_access(): void
    {
        $subscription = $this->subscription(['platform' => 'revenuecat', 'store' => 'PLAY_STORE', 'provider_subscription_id' => 'GPA.1']);
        $this->mock(RevenueCatService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('revokeEntitlements'));

        $this->actingAs($this->member, 'api')->postJson("/api/subscriptions/{$subscription->id}/cancel")
            ->assertStatus(422)
            ->assertJsonPath('message', 'This subscription is billed by the Google Play. Cancel it in your Google Play subscription settings; you keep your benefits until the end of the period you paid for.');

        $this->assertSame('active', $subscription->fresh()->status);
        Notification::assertNothingSent();
    }

    public function test_store_purchase_and_expiry_notify_like_card_subscriptions(): void
    {
        $this->plan->update(['revenuecat_store_identifier_ios' => 'rc_premium']);
        $event = [
            'type' => 'INITIAL_PURCHASE',
            'app_user_id' => (string) $this->member->id,
            'product_id' => 'rc_premium',
            'store' => 'APP_STORE',
            'transaction_id' => 'txn_1',
            'original_transaction_id' => 'orig_1',
            'price' => 9.99,
            'currency' => 'USD',
            'expiration_at_ms' => now()->addMonth()->timestamp * 1000,
            'event_timestamp_ms' => now()->timestamp * 1000,
        ];

        $this->postRevenueCat(['id' => 'evt_1', ...$event]);
        $this->postRevenueCat(['id' => 'evt_2', ...$event, 'type' => 'EXPIRATION', 'expiration_reason' => 'UNSUBSCRIBE', 'expiration_at_ms' => now()->timestamp * 1000]);

        $this->assertMemberGot(SubscriptionUpdateNotification::STARTED);
        $this->assertMemberGot(SubscriptionUpdateNotification::ENDED);
        $this->assertAdminsGot('subscription_started');
    }

    public function test_every_email_renders_with_the_shared_template(): void
    {
        $subscription = $this->subscription();
        $payment = Transaction::create([
            'provider_transaction_id' => 'pi_r', 'user_id' => $this->member->id, 'plan_id' => $this->plan->id, 'subscription_id' => $subscription->id,
            'amount' => 9.99, 'refunded_amount' => 9.99, 'currency' => 'usd', 'status' => 'refunded', 'card_brand' => 'visa', 'card_last4' => '4242',
            'paid_at' => now(), 'period_start' => now(), 'period_end' => now()->addMonth(),
        ]);

        foreach ([
            SubscriptionUpdateNotification::STARTED, SubscriptionUpdateNotification::RENEWED, SubscriptionUpdateNotification::CANCELLATION_SCHEDULED,
            SubscriptionUpdateNotification::RESUMED, SubscriptionUpdateNotification::PAYMENT_FAILED, SubscriptionUpdateNotification::ENDED,
            SubscriptionUpdateNotification::REFUNDED,
        ] as $event) {
            $mail = (new SubscriptionUpdateNotification($event, $subscription, $payment))->toMail($this->member);
            $html = (string) $mail->render();

            $this->assertStringContainsString('Mind Unite Logo', $html, $event);
            $this->assertStringContainsString('Hello <strong>Jane</strong>', $html, $event);
            $this->assertStringContainsString('Premium', $html, $event);
            $this->assertStringEndsWith(' - Mind Unite', $mail->subject, $event);
        }
    }

    private function postRevenueCat(array $event): void
    {
        $body = json_encode(['event' => $event, 'subscriber' => ['app_user_id' => (string) $this->member->id]]);
        $timestamp = (string) time();
        $signature = 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, 'test_secret');

        $this->call('POST', '/api/webhooks/revenuecat', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_REVENUECAT_WEBHOOK_SIGNATURE' => $signature,
        ], $body)->assertOk();
    }
}
