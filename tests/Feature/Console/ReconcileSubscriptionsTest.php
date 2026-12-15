<?php

namespace Tests\Feature\Console;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Billing\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Stripe\Exception\InvalidRequestException;
use Stripe\Invoice;
use Stripe\PaymentIntent;
use Stripe\Subscription as StripeSubscription;
use Tests\TestCase;

class ReconcileSubscriptionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->plan = Plan::create([
            'name' => 'Pro',
            'billing_rate' => 9.99,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'features' => ['search_profiles'],
            'stripe_product_id' => 'prod_1',
            'stripe_price_id' => 'price_1',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function subscription(array $attributes): Subscription
    {
        return Subscription::create(array_merge([
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'platform' => 'stripe',
            'status' => 'active',
            'current_period_start' => now()->subMonths(2),
            'current_period_end' => now()->subMonth(),
        ], $attributes));
    }

    public function test_paid_invoices_whose_webhook_was_lost_are_recorded_once(): void
    {
        $subscription = $this->subscription([
            'provider_subscription_id' => 'sub_live',
            'provider_customer_id' => 'cus_1',
            'status' => 'past_due',
            'current_period_start' => now()->subDays(5),
            'current_period_end' => now()->addDays(25),
        ]);
        $paidAt = now()->subDays(5)->startOfSecond();
        $invoice = Invoice::constructFrom([
            'id' => 'in_lost',
            'subscription' => 'sub_live',
            'amount_paid' => 999,
            'currency' => 'usd',
            'status_transitions' => ['paid_at' => $paidAt->timestamp],
            'lines' => ['data' => [['period' => ['start' => $paidAt->timestamp, 'end' => $paidAt->copy()->addMonth()->timestamp]]]],
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($invoice): void {
            $mock->shouldReceive('paidInvoicesForSubscription')->twice()->with('sub_live', \Mockery::any())->andReturn([$invoice]);
            $mock->shouldReceive('paymentIntentIdForInvoice')->once()->with('in_lost')->andReturn('pi_lost');
            $mock->shouldReceive('retrievePaymentIntent')->once()->with('pi_lost')->andReturn(PaymentIntent::constructFrom(['id' => 'pi_lost']));
        });

        $this->artisan('subscriptions:reconcile --invoices')->assertSuccessful();
        $this->artisan('subscriptions:reconcile --invoices')->assertSuccessful();

        $this->assertSame(1, Transaction::where('provider_invoice_id', 'in_lost')->count());
        $transaction = Transaction::where('provider_invoice_id', 'in_lost')->first();
        $this->assertSame('pi_lost', $transaction->provider_transaction_id);
        $this->assertSame($paidAt->timestamp, $transaction->paid_at->timestamp);
        // Recording an old payment must not overrule what Stripe says about the subscription now.
        $this->assertSame('past_due', $subscription->fresh()->status);
    }

    public function test_a_renewal_we_missed_is_picked_up_from_stripe(): void
    {
        $subscription = $this->subscription(['provider_subscription_id' => 'sub_renewed']);
        $renewedUntil = now()->addMonth()->startOfSecond();

        $this->mock(StripeService::class, function (MockInterface $mock) use ($renewedUntil): void {
            $mock->shouldReceive('retrieveSubscription')->once()->with('sub_renewed')->andReturn(
                StripeSubscription::constructFrom(['id' => 'sub_renewed', 'status' => 'active', 'cancel_at_period_end' => false]),
            );
            $mock->shouldReceive('periodDatesFromSubscription')->once()->andReturn([now()->startOfSecond(), $renewedUntil]);
        });

        $this->artisan('subscriptions:reconcile')->assertSuccessful();

        $subscription->refresh();
        $this->assertSame('active', $subscription->status);
        $this->assertSame($renewedUntil->timestamp, $subscription->current_period_end->timestamp);
    }

    public function test_a_subscription_gone_from_stripe_expires(): void
    {
        $subscription = $this->subscription(['provider_subscription_id' => 'sub_gone']);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrieveSubscription')->once()->andThrow(
                InvalidRequestException::factory('No such subscription', 404),
            );
        });

        $this->artisan('subscriptions:reconcile')->assertSuccessful();

        $this->assertSame('expired', $subscription->fresh()->status);
    }

    public function test_an_ended_row_with_no_stripe_subscription_expires(): void
    {
        $subscription = $this->subscription(['provider_subscription_id' => null]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrieveSubscription')->never();
        });

        $this->artisan('subscriptions:reconcile')->assertSuccessful();

        $this->assertSame('expired', $subscription->fresh()->status);
    }

    public function test_current_subscriptions_are_not_checked(): void
    {
        $subscription = $this->subscription(['provider_subscription_id' => 'sub_current', 'current_period_end' => now()->addWeek()]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrieveSubscription')->never();
        });

        $this->artisan('subscriptions:reconcile')->assertSuccessful();

        $this->assertSame('active', $subscription->fresh()->status);
    }
}
