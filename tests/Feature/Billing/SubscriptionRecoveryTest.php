<?php

namespace Tests\Feature\Billing;

use App\Enums\OtpType;
use App\Models\Otp;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserProfile;
use App\Notifications\SubscriptionUpdateNotification;
use App\Services\Billing\BillingWebhookService;
use App\Services\Billing\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Stripe\Customer;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\CardException;
use Stripe\Invoice;
use Stripe\PaymentMethod;
use Stripe\SetupIntent;
use Stripe\Subscription as StripeSubscription;
use Tests\TestCase;

/**
 * What happens when a renewal fails or a member cancels: they can replace the card (and the
 * unpaid renewal is charged to it at once), canceling while unpaid ends the plan without a later
 * charge, and a member whose plan lapsed can subscribe again without the old one still retrying.
 */
class SubscriptionRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Notification::fake();

        $this->member = User::factory()->create(['is_verified' => true, 'email' => 'member@example.com']);
        $this->member->assignRole(Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']));
        UserProfile::create(['user_id' => $this->member->id]);

        $this->plan = Plan::create([
            'name' => 'Premium Monthly', 'plan_type' => 'premium', 'billing_rate' => 4.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['job_applications'],
            'stripe_product_id' => 'prod_p', 'stripe_price_id' => 'price_p',
        ]);
    }

    private function subscription(array $overrides = []): Subscription
    {
        return Subscription::create(array_merge([
            'user_id' => $this->member->id,
            'plan_id' => $this->plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_live',
            'status' => 'active',
            'current_period_start' => now()->subDays(2),
            'current_period_end' => now()->addMonth(),
        ], $overrides));
    }

    private function stripeSubscription(string $status, string $invoiceStatus = 'paid'): StripeSubscription
    {
        return StripeSubscription::constructFrom([
            'id' => 'sub_live',
            'status' => $status,
            'customer' => 'cus_member',
            'latest_invoice' => ['id' => 'in_renewal', 'status' => $invoiceStatus],
            'default_payment_method' => ['id' => 'pm_old', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 4, 'exp_year' => 2030]],
        ]);
    }

    private function newCard(string $customer = 'cus_member'): PaymentMethod
    {
        return PaymentMethod::constructFrom(['id' => 'pm_new', 'customer' => $customer]);
    }

    public function test_member_sees_the_card_their_plan_renews_with(): void
    {
        $subscription = $this->subscription();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrieveSubscriptionForBilling')->once()->with('sub_live')->andReturn($this->stripeSubscription('active'));
        });

        $this->actingAs($this->member, 'api')
            ->getJson("/api/subscriptions/{$subscription->id}/payment-method")
            ->assertOk()
            ->assertJsonPath('data.card.brand', 'visa')
            ->assertJsonPath('data.card.last4', '4242')
            ->assertJsonPath('data.card.exp_year', 2030);
    }

    public function test_setup_returns_a_setup_intent_for_the_members_customer(): void
    {
        $subscription = $this->subscription();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrieveSubscriptionForBilling')->once()->andReturn($this->stripeSubscription('active'));
            $mock->shouldReceive('createCardSetupIntent')->once()->with('cus_member')
                ->andReturn(SetupIntent::constructFrom(['id' => 'seti_1', 'client_secret' => 'seti_1_secret']));
        });

        $this->actingAs($this->member, 'api')
            ->postJson("/api/subscriptions/{$subscription->id}/payment-method/setup")
            ->assertOk()
            ->assertJsonPath('data.client_secret', 'seti_1_secret');
    }

    public function test_a_new_card_is_used_for_future_renewals_without_charging_now(): void
    {
        $subscription = $this->subscription();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrieveSubscriptionForBilling')->once()->andReturn($this->stripeSubscription('active'));
            $mock->shouldReceive('retrievePaymentMethod')->once()->with('pm_new')->andReturn($this->newCard());
            $mock->shouldReceive('useCardForSubscription')->once()->with('cus_member', 'sub_live', 'pm_new');
            $mock->shouldNotReceive('payInvoice');
        });

        $this->actingAs($this->member, 'api')
            ->postJson("/api/subscriptions/{$subscription->id}/payment-method", ['payment_method' => 'pm_new'])
            ->assertOk()
            ->assertJsonPath('data.status', 'updated');
    }

    public function test_a_card_of_another_customer_is_refused(): void
    {
        $subscription = $this->subscription();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrieveSubscriptionForBilling')->once()->andReturn($this->stripeSubscription('active'));
            $mock->shouldReceive('retrievePaymentMethod')->once()->andReturn($this->newCard('cus_someone_else'));
            $mock->shouldNotReceive('useCardForSubscription');
        });

        $this->actingAs($this->member, 'api')
            ->postJson("/api/subscriptions/{$subscription->id}/payment-method", ['payment_method' => 'pm_new'])
            ->assertStatus(422);
    }

    public function test_another_members_subscription_cannot_be_touched(): void
    {
        $subscription = $this->subscription();
        $stranger = User::factory()->create(['email' => 'stranger@example.com']);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('createCardSetupIntent');
        });

        $this->actingAs($stranger, 'api')
            ->postJson("/api/subscriptions/{$subscription->id}/payment-method/setup")
            ->assertForbidden();
    }

    public function test_a_failed_renewal_is_charged_to_the_new_card_at_once(): void
    {
        $subscription = $this->subscription(['status' => 'past_due', 'payment_failed_at' => now()->subDays(5)]);
        $paidInvoice = Invoice::constructFrom(['id' => 'in_renewal', 'status' => 'paid']);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($paidInvoice): void {
            $mock->shouldReceive('retrieveSubscriptionForBilling')->once()->andReturn($this->stripeSubscription('past_due', 'open'));
            $mock->shouldReceive('retrievePaymentMethod')->once()->andReturn($this->newCard());
            $mock->shouldReceive('useCardForSubscription')->once();
            $mock->shouldReceive('payInvoice')->once()->with('in_renewal', 'pm_new')->andReturn($paidInvoice);
        });
        $this->mock(BillingWebhookService::class, function (MockInterface $mock) use ($paidInvoice): void {
            $mock->shouldReceive('handleInvoicePaid')->once()->with($paidInvoice);
        });

        $this->actingAs($this->member, 'api')
            ->postJson("/api/subscriptions/{$subscription->id}/payment-method", ['payment_method' => 'pm_new'])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');
    }

    public function test_a_declined_new_card_says_why(): void
    {
        $subscription = $this->subscription(['status' => 'past_due', 'payment_failed_at' => now()->subDay()]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrieveSubscriptionForBilling')->once()->andReturn($this->stripeSubscription('past_due', 'open'));
            $mock->shouldReceive('retrievePaymentMethod')->once()->andReturn($this->newCard());
            $mock->shouldReceive('useCardForSubscription')->once();
            $mock->shouldReceive('payInvoice')->once()->andThrow(
                CardException::factory('Your card has insufficient funds.', 402, null, null, null, 'card_declined'),
            );
        });

        $this->actingAs($this->member, 'api')
            ->postJson("/api/subscriptions/{$subscription->id}/payment-method", ['payment_method' => 'pm_new'])
            ->assertStatus(422)
            ->assertJsonPath('data.reason', 'card_declined')
            ->assertJsonPath('message', "Your card was saved, but the payment didn't go through: Your card has insufficient funds.");
    }

    public function test_a_bank_check_returns_the_secret_and_the_second_call_records_the_payment(): void
    {
        $subscription = $this->subscription(['status' => 'past_due', 'payment_failed_at' => now()->subDay()]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrieveSubscriptionForBilling')->twice()->andReturn(
                $this->stripeSubscription('past_due', 'open'),
                $this->stripeSubscription('active', 'paid'),
            );
            $mock->shouldReceive('retrievePaymentMethod')->twice()->andReturn($this->newCard());
            $mock->shouldReceive('useCardForSubscription')->twice();
            $mock->shouldReceive('payInvoice')->once()->andThrow(
                CardException::factory('Authentication required.', 402, null, null, null, 'invoice_payment_intent_requires_action'),
            );
            $mock->shouldReceive('invoiceConfirmationSecret')->once()->with('in_renewal')->andReturn('pi_secret_3ds');
            $mock->shouldReceive('retrieveInvoice')->once()->with('in_renewal')
                ->andReturn(Invoice::constructFrom(['id' => 'in_renewal', 'status' => 'paid']));
        });
        $this->mock(BillingWebhookService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('handleInvoicePaid')->once();
        });

        $this->actingAs($this->member, 'api')
            ->postJson("/api/subscriptions/{$subscription->id}/payment-method", ['payment_method' => 'pm_new'])
            ->assertOk()
            ->assertJsonPath('data.status', 'requires_action')
            ->assertJsonPath('data.payment_intent_client_secret', 'pi_secret_3ds');

        $this->actingAs($this->member, 'api')
            ->postJson("/api/subscriptions/{$subscription->id}/payment-method", ['payment_method' => 'pm_new'])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');
    }

    public function test_canceling_while_a_renewal_is_unpaid_ends_it_now_without_a_later_charge(): void
    {
        $subscription = $this->subscription(['status' => 'past_due', 'payment_failed_at' => now()->subDay()]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('endUnpaidSubscription')->once()->with('sub_live');
            $mock->shouldNotReceive('cancelSubscription');
        });

        $this->actingAs($this->member, 'api')
            ->postJson("/api/subscriptions/{$subscription->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.subscription.status', 'canceled');

        $subscription->refresh();
        $this->assertSame('canceled', $subscription->status);
        $this->assertFalse($subscription->grantsAccess());

        Notification::assertSentTo($this->member, SubscriptionUpdateNotification::class, function (SubscriptionUpdateNotification $notification): bool {
            return $notification->event === SubscriptionUpdateNotification::ENDED
                && $notification->context['reason'] === SubscriptionUpdateNotification::ENDED_BY_MEMBER_UNPAID
                && str_contains((string) $notification->toMail($this->member)->render(), 'the unpaid amount was dropped');
        });
    }

    public function test_canceling_an_unpaid_plan_keeps_it_when_stripe_cannot_be_reached(): void
    {
        $subscription = $this->subscription(['status' => 'past_due', 'payment_failed_at' => now()->subDay()]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('endUnpaidSubscription')->once()->andThrow(new ApiConnectionException('timeout'));
        });

        $this->actingAs($this->member, 'api')
            ->postJson("/api/subscriptions/{$subscription->id}/cancel")
            ->assertStatus(422);

        $this->assertSame('past_due', $subscription->fresh()->status);
    }

    public function test_status_tells_a_member_whose_plan_is_paused_for_payment(): void
    {
        $subscription = $this->subscription(['status' => 'past_due', 'payment_failed_at' => now()->subDays(10)]);

        $this->actingAs($this->member, 'api')
            ->getJson('/api/subscriptions/status')
            ->assertOk()
            ->assertJsonPath('data.isActive', false)
            ->assertJsonPath('data.paymentIssue.subscription_id', $subscription->id)
            ->assertJsonPath('data.paymentIssue.plan', 'Premium Monthly');
    }

    public function test_a_member_in_grace_is_told_to_fix_the_card_instead_of_buying_again(): void
    {
        $this->subscription(['status' => 'past_due', 'payment_failed_at' => now()->subDay()]);

        $this->actingAs($this->member, 'api')
            ->postJson('/api/subscriptions/send-otp', ['plan_id' => $this->plan->id, 'checkout_type' => 'stripe'])
            ->assertStatus(422)
            ->assertJsonPath('data.reason', 'payment_failed');
    }

    public function test_subscribing_again_after_a_lapsed_renewal_ends_the_old_subscription(): void
    {
        $old = $this->subscription(['status' => 'past_due', 'payment_failed_at' => now()->subDays(10), 'provider_subscription_id' => 'sub_old']);

        Otp::create([
            'user_id' => $this->member->id, 'type' => OtpType::SUBSCRIPTION->value,
            'otp' => '1234', 'expires_at' => now()->addMinutes(5),
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getOrCreateCustomer')->once()->andReturn(Customer::constructFrom(['id' => 'cus_member']));
            $mock->shouldReceive('endUnpaidSubscriptions')->once()->with('cus_member')->andReturn(['sub_old']);
            // Stops the checkout right after: what matters here is that the old one was ended first.
            $mock->shouldReceive('liveSubscriptionIds')->once()->andReturn(['sub_other']);
        });

        $this->actingAs($this->member, 'api')
            ->postJson('/api/subscriptions/create', [
                'plan_id' => $this->plan->id, 'otp' => '1234', 'payment_method' => 'pm_new', 'checkout_type' => 'stripe',
            ])
            ->assertStatus(422);

        $this->assertSame('canceled', $old->fresh()->status);
    }
}
