<?php

namespace Tests\Feature\Api;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Billing\StripeService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Stripe\Checkout\Session;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\PaymentIntent;
use Stripe\Subscription as StripeSubscription;
use Tests\TestCase;

class StripeWebhookTest extends TestCase
{
    use RefreshDatabase;

    private Plan $plan;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['first_name' => 'John', 'last_name' => 'Doe']);
        $this->plan = Plan::create([
            'name' => 'Pro', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['search_profiles'],
            'stripe_product_id' => 'prod_1', 'stripe_price_id' => 'price_1',
        ]);
    }

    private function postWebhook(array $event): TestResponse
    {
        return $this->postJson('/api/webhooks/stripe', $event, ['Stripe-Signature' => 't=1,v1=test']);
    }

    public function test_checkout_completed_creates_subscription_and_transaction(): void
    {
        $sessionData = [
            'id' => 'cs_1',
            'client_reference_id' => (string) $this->user->id,
            'metadata' => ['user_id' => (string) $this->user->id, 'plan_id' => (string) $this->plan->id],
            'customer' => 'cus_1',
            'currency' => 'usd',
            'amount_total' => 999,
            'subscription' => [
                'id' => 'sub_1',
                'current_period_start' => now()->timestamp,
                'current_period_end' => now()->addMonth()->timestamp,
                'cancel_at_period_end' => false,
                'items' => ['data' => [['price' => ['id' => 'price_1', 'product' => 'prod_1']]]],
            ],
            'payment_intent' => [
                'id' => 'pi_1',
                'payment_method' => ['id' => 'pm_1', 'card' => ['brand' => 'visa', 'last4' => '4242']],
            ],
        ];

        $event = Event::constructFrom([
            'id' => 'evt_1',
            'type' => 'checkout.session.completed',
            'data' => ['object' => $sessionData],
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($event, $sessionData): void {
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('constructEvent')->once()->andReturn($event);
            $mock->shouldReceive('retrieveSession')->once()->andReturn(
                Session::constructFrom($sessionData),
            );
        });

        $response = $this->postWebhook([]);

        $response->assertOk()->assertJsonPath('received', true);

        $this->assertDatabaseHas('subscriptions', [
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'provider_subscription_id' => 'sub_1',
            'provider_customer_id' => 'cus_1',
            'status' => 'active',
            'price_id' => 'price_1',
        ]);

        $this->assertDatabaseHas('transactions', [
            'provider_transaction_id' => 'pi_1',
            'checkout_session_id' => 'cs_1',
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'amount' => 9.99,
            'status' => 'succeeded',
            'card_brand' => 'visa',
            'card_last4' => '4242',
        ]);
    }

    public function test_checkout_completed_uses_billing_anchor_when_period_dates_missing(): void
    {
        $anchor = now();

        $sessionData = [
            'id' => 'cs_1b',
            'client_reference_id' => (string) $this->user->id,
            'metadata' => ['user_id' => (string) $this->user->id, 'plan_id' => (string) $this->plan->id],
            'customer' => 'cus_1',
            'currency' => 'usd',
            'amount_total' => 999,
            'subscription' => [
                'id' => 'sub_1b',
                'billing_cycle_anchor' => $anchor->timestamp,
                'cancel_at_period_end' => false,
                'items' => ['data' => [['price' => ['id' => 'price_1', 'product' => 'prod_1']]]],
            ],
            'payment_intent' => [
                'id' => 'pi_1b',
                'payment_method' => ['id' => 'pm_1b', 'card' => ['brand' => 'visa', 'last4' => '4242']],
            ],
        ];

        $event = Event::constructFrom([
            'id' => 'evt_1b',
            'type' => 'checkout.session.completed',
            'data' => ['object' => $sessionData],
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($event, $sessionData): void {
            $mock->shouldReceive('constructEvent')->once()->andReturn($event);
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('retrieveSession')->once()->andReturn(
                Session::constructFrom($sessionData),
            );
        });

        $this->postWebhook([])->assertOk();

        $subscription = Subscription::where('provider_subscription_id', 'sub_1b')->first();

        $this->assertNotNull($subscription);
        $this->assertEquals(
            $anchor->copy()->addMonth()->toDateTimeString(),
            $subscription->current_period_end->toDateTimeString(),
        );
        $this->assertGreaterThan(20, (int) ceil(
            ($subscription->current_period_end->timestamp - now()->timestamp) / 86400,
        ));
    }

    public function test_checkout_completed_records_transaction_from_subscription_invoice(): void
    {
        $sessionData = [
            'id' => 'cs_2',
            'client_reference_id' => (string) $this->user->id,
            'metadata' => ['user_id' => (string) $this->user->id, 'plan_id' => (string) $this->plan->id],
            'customer' => 'cus_1',
            'currency' => 'usd',
            'amount_total' => 1999,
            'subscription' => [
                'id' => 'sub_2',
                'current_period_start' => now()->timestamp,
                'current_period_end' => now()->addMonth()->timestamp,
                'cancel_at_period_end' => false,
                'items' => ['data' => [['price' => ['id' => 'price_1', 'product' => 'prod_1']]]],
                'latest_invoice' => [
                    'payment_intent' => [
                        'id' => 'pi_2',
                        'payment_method' => ['id' => 'pm_2', 'card' => ['brand' => 'mastercard', 'last4' => '1111']],
                    ],
                ],
            ],
        ];

        $event = Event::constructFrom([
            'id' => 'evt_2',
            'type' => 'checkout.session.completed',
            'data' => ['object' => $sessionData],
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($event, $sessionData): void {
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('constructEvent')->once()->andReturn($event);
            $mock->shouldReceive('retrieveSession')->once()->andReturn(
                Session::constructFrom($sessionData),
            );
        });

        $response = $this->postWebhook([]);

        $response->assertOk()->assertJsonPath('received', true);

        $this->assertDatabaseHas('transactions', [
            'provider_transaction_id' => 'pi_2',
            'checkout_session_id' => 'cs_2',
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'amount' => 19.99,
            'status' => 'succeeded',
            'card_brand' => 'mastercard',
            'card_last4' => '1111',
        ]);
    }

    public function test_checkout_completed_records_transaction_via_payment_intent_lookup(): void
    {
        $sessionData = [
            'id' => 'cs_3',
            'client_reference_id' => (string) $this->user->id,
            'metadata' => ['user_id' => (string) $this->user->id, 'plan_id' => (string) $this->plan->id],
            'customer' => 'cus_1',
            'currency' => 'usd',
            'amount_total' => 1499,
            'subscription' => [
                'id' => 'sub_3',
                'current_period_start' => now()->timestamp,
                'current_period_end' => now()->addMonth()->timestamp,
                'cancel_at_period_end' => false,
                'items' => ['data' => [['price' => ['id' => 'price_1', 'product' => 'prod_1']]]],
            ],
        ];

        $event = Event::constructFrom([
            'id' => 'evt_3',
            'type' => 'checkout.session.completed',
            'data' => ['object' => $sessionData],
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($event, $sessionData): void {
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('constructEvent')->once()->andReturn($event);
            $mock->shouldReceive('retrieveSession')->once()->andReturn(
                Session::constructFrom($sessionData),
            );
            $mock->shouldReceive('findPaymentIntentBySession')->once()
                ->with('cs_3', 'cus_1')
                ->andReturn(PaymentIntent::constructFrom([
                    'id' => 'pi_3',
                    'amount' => 1499,
                    'currency' => 'usd',
                    'payment_method' => ['id' => 'pm_3', 'card' => ['brand' => 'visa', 'last4' => '4242']],
                ]));
        });

        $response = $this->postWebhook([]);

        $response->assertOk()->assertJsonPath('received', true);

        $this->assertDatabaseHas('transactions', [
            'provider_transaction_id' => 'pi_3',
            'checkout_session_id' => 'cs_3',
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'amount' => 14.99,
            'status' => 'succeeded',
            'card_brand' => 'visa',
            'card_last4' => '4242',
        ]);
    }

    public function test_subscription_updated_syncs_plan_change_by_price_id(): void
    {
        $newPlan = Plan::create([
            'name' => 'Premium', 'billing_rate' => 19.99, 'billing_cycle' => 'yearly',
            'status' => 'active', 'features' => ['search_profiles'],
            'stripe_product_id' => 'prod_2', 'stripe_price_id' => 'price_new',
        ]);

        Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_1',
            'status' => 'active',
            'price_id' => 'price_1',
        ]);

        $event = Event::constructFrom([
            'id' => 'evt_2',
            'type' => 'customer.subscription.updated',
            'data' => [
                'object' => [
                    'id' => 'sub_1',
                    'status' => 'active',
                    'cancel_at_period_end' => false,
                    'current_period_start' => now()->timestamp,
                    'current_period_end' => now()->addYear()->timestamp,
                    'items' => ['data' => [['price' => ['id' => 'price_new', 'product' => 'prod_2']]]],
                ],
            ],
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($event): void {
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('constructEvent')->once()->andReturn($event);
        });

        $this->postWebhook([])->assertOk();

        $this->assertDatabaseHas('subscriptions', [
            'provider_subscription_id' => 'sub_1',
            'plan_id' => $newPlan->id,
            'status' => 'active',
            'price_id' => 'price_new',
        ]);
    }

    public function test_subscription_deleted_marks_subscription_canceled(): void
    {
        Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_1',
            'status' => 'active',
        ]);

        $event = Event::constructFrom([
            'id' => 'evt_3',
            'type' => 'customer.subscription.deleted',
            'data' => [
                'object' => [
                    'id' => 'sub_1',
                    'canceled_at' => now()->timestamp,
                    'ended_at' => now()->timestamp,
                ],
            ],
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($event): void {
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('constructEvent')->once()->andReturn($event);
        });

        $this->postWebhook([])->assertOk();

        $this->assertDatabaseHas('subscriptions', [
            'provider_subscription_id' => 'sub_1',
            'status' => 'canceled',
        ]);
    }

    public function test_payment_intent_failed_creates_failed_transaction(): void
    {
        Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_1',
            'status' => 'active',
        ]);

        $event = Event::constructFrom([
            'id' => 'evt_4',
            'type' => 'payment_intent.payment_failed',
            'data' => [
                'object' => [
                    'id' => 'pi_2',
                    'subscription' => 'sub_1',
                    'amount' => 999,
                    'currency' => 'usd',
                    'payment_method' => ['id' => 'pm_2', 'card' => ['brand' => 'mastercard', 'last4' => '1234']],
                ],
            ],
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($event): void {
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('constructEvent')->once()->andReturn($event);
        });

        $this->postWebhook([])->assertOk();

        $this->assertDatabaseHas('transactions', [
            'provider_transaction_id' => 'pi_2',
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'amount' => 9.99,
            'status' => 'failed',
            'card_brand' => 'mastercard',
            'card_last4' => '1234',
        ]);
    }

    public function test_payment_intent_failed_resolves_subscription_via_order_reference(): void
    {
        $sessionData = [
            'id' => 'cs_4',
            'client_reference_id' => (string) $this->user->id,
            'metadata' => ['user_id' => (string) $this->user->id, 'plan_id' => (string) $this->plan->id],
            'customer' => 'cus_1',
            'amount_total' => 999,
            'subscription' => [
                'id' => 'sub_4',
                'current_period_start' => now()->timestamp,
                'current_period_end' => now()->addMonth()->timestamp,
                'cancel_at_period_end' => false,
                'items' => ['data' => [['price' => ['id' => 'price_1', 'product' => 'prod_1']]]],
            ],
        ];

        $event = Event::constructFrom([
            'id' => 'evt_5',
            'type' => 'payment_intent.payment_failed',
            'data' => [
                'object' => [
                    'id' => 'pi_4',
                    'amount' => 999,
                    'currency' => 'usd',
                    'payment_details' => ['order_reference' => 'cs_4'],
                    'payment_method' => ['id' => 'pm_4', 'card' => ['brand' => 'visa', 'last4' => '9999']],
                ],
            ],
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($event, $sessionData): void {
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('constructEvent')->once()->andReturn($event);
            $mock->shouldReceive('retrieveSession')->once()->with('cs_4')->andReturn(
                Session::constructFrom($sessionData),
            );
            $mock->shouldReceive('retrieveSubscription')->once()->with('sub_4')->andReturn(
                StripeSubscription::constructFrom([
                    'id' => 'sub_4',
                    'customer' => 'cus_1',
                    'status' => 'active',
                    'current_period_start' => now()->timestamp,
                    'current_period_end' => now()->addMonth()->timestamp,
                    'cancel_at_period_end' => false,
                    'metadata' => ['user_id' => (string) $this->user->id, 'plan_id' => (string) $this->plan->id],
                    'items' => ['data' => [['price' => ['id' => 'price_1', 'product' => 'prod_1']]]],
                ]),
            );
        });

        $this->postWebhook([])->assertOk();

        $this->assertDatabaseHas('subscriptions', [
            'provider_subscription_id' => 'sub_4',
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
        ]);

        $this->assertDatabaseHas('transactions', [
            'provider_transaction_id' => 'pi_4',
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'amount' => 9.99,
            'status' => 'failed',
        ]);
    }

    public function test_invoice_paid_records_transaction_without_payment_intent(): void
    {
        Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_5',
            'provider_customer_id' => 'cus_1',
            'status' => 'active',
        ]);

        $event = Event::constructFrom([
            'id' => 'evt_6',
            'type' => 'invoice.paid',
            'data' => [
                'object' => [
                    'id' => 'in_5',
                    'subscription' => 'sub_5',
                    'amount_paid' => 2999,
                    'currency' => 'usd',
                    'period_start' => now()->timestamp,
                    'period_end' => now()->addMonth()->timestamp,
                ],
            ],
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($event): void {
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('constructEvent')->once()->andReturn($event);
            $mock->shouldReceive('paymentIntentIdForInvoice')->once()->with('in_5')->andReturnNull();
            $mock->shouldReceive('findPaymentIntentBySession')->once()
                ->with('in_5', 'cus_1')
                ->andReturn(null);
        });

        $this->postWebhook([])->assertOk();

        $this->assertDatabaseHas('transactions', [
            'provider_transaction_id' => 'inv_in_5',
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'amount' => 29.99,
            'status' => 'succeeded',
        ]);
    }

    public function test_charge_refunded_resolves_subscription_via_order_reference(): void
    {
        Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_6',
            'provider_customer_id' => 'cus_1',
            'status' => 'active',
        ]);

        $event = Event::constructFrom([
            'id' => 'evt_7',
            'type' => 'charge.refunded',
            'data' => [
                'object' => [
                    'id' => 'ch_6',
                    'payment_intent' => 'pi_6',
                    'amount_refunded' => 999,
                    'currency' => 'usd',
                ],
            ],
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($event): void {
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('constructEvent')->once()->andReturn($event);
            $mock->shouldReceive('retrievePaymentIntent')->once()->with('pi_6')->andReturn(
                PaymentIntent::constructFrom([
                    'id' => 'pi_6',
                    'payment_details' => ['order_reference' => 'cs_6'],
                    'payment_method' => ['id' => 'pm_6', 'card' => ['brand' => 'visa', 'last4' => '1111']],
                ]),
            );
            $mock->shouldReceive('retrieveSession')->once()->with('cs_6')->andReturn(
                Session::constructFrom([
                    'id' => 'cs_6',
                    'metadata' => ['user_id' => (string) $this->user->id, 'plan_id' => (string) $this->plan->id],
                    'subscription' => ['id' => 'sub_6', 'items' => ['data' => [['price' => ['id' => 'price_1', 'product' => 'prod_1']]]]],
                ]),
            );
        });

        $this->postWebhook([])->assertOk();

        $this->assertDatabaseHas('transactions', [
            'provider_transaction_id' => 'pi_6',
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'amount' => 9.99,
            'status' => 'refunded',
        ]);
    }

    public function test_charge_refunded_marks_transaction_refunded(): void
    {
        $subscription = Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_1',
            'status' => 'active',
        ]);

        Transaction::create([
            'provider_transaction_id' => 'pi_1',
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'subscription_id' => $subscription->id,
            'amount' => 9.99,
            'status' => 'succeeded',
            'paid_at' => now(),
        ]);

        $event = Event::constructFrom([
            'id' => 'evt_5',
            'type' => 'charge.refunded',
            'data' => [
                'object' => [
                    'id' => 'ch_1',
                    'payment_intent' => 'pi_1',
                    'amount_refunded' => 500,
                    'currency' => 'usd',
                ],
            ],
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($event): void {
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('constructEvent')->once()->andReturn($event);
            // A full refund of the current payment ends the plan: Stripe must not bill again.
            $mock->shouldReceive('cancelSubscriptionNow')->once()->with('sub_1');
        });

        $this->postWebhook([])->assertOk();

        $this->assertDatabaseHas('transactions', [
            'provider_transaction_id' => 'pi_1',
            'status' => 'refunded',
            'refunded_amount' => 5.00,
        ]);
        $this->assertSame('canceled', $subscription->fresh()->status);
        $this->assertFalse($this->user->fresh()->hasActiveSubscription());
    }

    public function test_invoice_paid_creates_renewal_transaction(): void
    {
        Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_1',
            'status' => 'active',
        ]);

        $event = Event::constructFrom([
            'id' => 'evt_6',
            'type' => 'invoice.paid',
            'data' => [
                'object' => [
                    'id' => 'in_1',
                    'subscription' => 'sub_1',
                    'payment_intent' => 'pi_3',
                    'amount_paid' => 999,
                    'currency' => 'usd',
                    'period_start' => now()->timestamp,
                    'period_end' => now()->addMonth()->timestamp,
                ],
            ],
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock) use ($event): void {
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('constructEvent')->once()->andReturn($event);
            $mock->shouldReceive('retrievePaymentIntent')->once()->andReturn(
                PaymentIntent::constructFrom([
                    'id' => 'pi_3',
                    'payment_method' => ['id' => 'pm_3', 'card' => ['brand' => 'visa', 'last4' => '4242']],
                ]),
            );
        });

        $this->postWebhook([])->assertOk();

        $this->assertDatabaseHas('transactions', [
            'provider_transaction_id' => 'pi_3',
            'user_id' => $this->user->id,
            'status' => 'succeeded',
            'amount' => 9.99,
        ]);
    }

    public function test_renewal_invoice_extends_to_the_paid_period_not_the_invoice_period(): void
    {
        $paidUntil = now()->addDays(5);
        $subscription = Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_1',
            'status' => 'active',
            'current_period_start' => now()->subDays(25),
            'current_period_end' => $paidUntil,
        ]);

        // On a renewal invoice, invoice.period_* is the period that just ended.
        $event = $this->invoicePaidEvent('in_renew', [
            'period_start' => now()->subDays(25)->timestamp,
            'period_end' => $paidUntil->timestamp,
            'lines' => ['data' => [[
                'period' => ['start' => $paidUntil->timestamp, 'end' => $paidUntil->copy()->addMonth()->timestamp],
            ]]],
        ]);

        $this->mockWebhookEvent($event);

        $this->postWebhook([])->assertOk();

        $this->assertSame(
            $paidUntil->copy()->addMonth()->timestamp,
            $subscription->fresh()->current_period_end->timestamp,
        );
    }

    public function test_invoice_paid_records_the_billed_period_and_when_it_was_paid(): void
    {
        $this->activeSubscription();
        $paidAt = now()->subHours(5)->startOfSecond();
        $periodStart = now()->subHours(5)->startOfSecond();
        $periodEnd = $periodStart->copy()->addMonth();

        $this->mockWebhookEvent($this->invoicePaidEvent('in_period', [
            'status_transitions' => ['paid_at' => $paidAt->timestamp],
            'lines' => ['data' => [['period' => ['start' => $periodStart->timestamp, 'end' => $periodEnd->timestamp]]]],
        ]));

        $this->postWebhook([])->assertOk();

        $transaction = Transaction::where('provider_transaction_id', 'pi_in_period')->firstOrFail();
        $this->assertSame('in_period', $transaction->provider_invoice_id);
        $this->assertSame($paidAt->timestamp, $transaction->paid_at->timestamp);
        $this->assertSame($periodStart->timestamp, $transaction->period_start->timestamp);
        $this->assertSame($periodEnd->timestamp, $transaction->period_end->timestamp);
    }

    public function test_invoice_paid_finds_the_payment_intent_through_invoice_payments(): void
    {
        $this->activeSubscription(['provider_customer_id' => 'cus_1']);

        $event = $this->invoicePaidEvent('in_dahlia', []);
        $event->data->object->payment_intent = null;

        $this->mock(StripeService::class, function (MockInterface $mock) use ($event): void {
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('constructEvent')->once()->andReturn($event);
            $mock->shouldReceive('paymentIntentIdForInvoice')->once()->with('in_dahlia')->andReturn('pi_real');
            $mock->shouldReceive('retrievePaymentIntent')->once()->with('pi_real')->andReturn(PaymentIntent::constructFrom([
                'id' => 'pi_real',
                'payment_method' => ['card' => ['brand' => 'visa', 'last4' => '4242']],
            ]));
            $mock->shouldNotReceive('findPaymentIntentBySession');
        });

        $this->postWebhook([])->assertOk();

        $this->assertDatabaseHas('transactions', ['provider_transaction_id' => 'pi_real', 'card_last4' => '4242']);
        $this->assertDatabaseMissing('transactions', ['provider_transaction_id' => 'inv_in_dahlia']);
    }

    public function test_an_older_invoice_never_moves_the_paid_up_date_backwards(): void
    {
        $paidUntil = now()->addMonths(2);
        $subscription = Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_1',
            'status' => 'active',
            'current_period_start' => now()->addMonth(),
            'current_period_end' => $paidUntil,
        ]);

        $this->mockWebhookEvent($this->invoicePaidEvent('in_old', [
            'lines' => ['data' => [['period' => ['start' => now()->timestamp, 'end' => now()->addMonth()->timestamp]]]],
        ]));

        $this->postWebhook([])->assertOk();

        $this->assertSame($paidUntil->timestamp, $subscription->fresh()->current_period_end->timestamp);
    }

    public function test_a_late_invoice_does_not_revive_an_ended_subscription(): void
    {
        $subscription = Subscription::create([
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_1',
            'status' => 'canceled',
            'ends_at' => now()->subDay(),
        ]);

        $this->mockWebhookEvent($this->invoicePaidEvent('in_late', [
            'lines' => ['data' => [['period' => ['start' => now()->timestamp, 'end' => now()->addMonth()->timestamp]]]],
        ]));

        $this->postWebhook([])->assertOk();

        $this->assertSame('canceled', $subscription->fresh()->status);
    }

    public function test_partial_refund_keeps_the_rest_as_revenue(): void
    {
        Transaction::create([
            'provider_transaction_id' => 'pi_1',
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'amount' => 9.99,
            'status' => 'succeeded',
            'paid_at' => now(),
        ]);

        $event = Event::constructFrom([
            'id' => 'evt_partial',
            'type' => 'charge.refunded',
            'data' => ['object' => ['id' => 'ch_1', 'payment_intent' => 'pi_1', 'amount' => 999, 'amount_refunded' => 300, 'currency' => 'usd']],
        ]);

        $this->mockWebhookEvent($event);

        $this->postWebhook([])->assertOk();

        $this->assertDatabaseHas('transactions', ['provider_transaction_id' => 'pi_1', 'status' => 'partially_refunded', 'refunded_amount' => 3.00]);
        $this->assertEqualsWithDelta(6.99, (float) Transaction::earning()->sum(DB::raw(Transaction::NET_AMOUNT)), 0.001);
    }

    public function test_webhook_is_refused_when_no_secret_is_configured(): void
    {
        config(['services.stripe.webhook_secret' => null]);

        $payload = json_encode(['id' => 'evt_forged', 'type' => 'invoice.paid', 'data' => ['object' => []]]);
        $timestamp = time();
        // Signed with an empty key: what an attacker could do if the secret were missing.
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", '');

        $this->call('POST', '/api/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $payload)->assertStatus(400);
    }

    public function test_failed_renewal_makes_the_member_past_due(): void
    {
        $subscription = $this->activeSubscription();

        $this->mockWebhookEvent($this->invoiceFailedEvent('subscription_cycle'));

        $this->postWebhook([])->assertOk();

        $this->assertSame('past_due', $subscription->fresh()->status);
        $this->assertDatabaseHas('transactions', ['provider_transaction_id' => 'pi_failed', 'status' => 'failed']);
    }

    public function test_first_invoice_waiting_for_3d_secure_is_not_past_due(): void
    {
        $subscription = $this->activeSubscription(['status' => 'incomplete']);

        $this->mockWebhookEvent($this->invoiceFailedEvent('subscription_create'));

        $this->postWebhook([])->assertOk();

        $this->assertSame('incomplete', $subscription->fresh()->status);
    }

    public function test_a_late_failure_event_does_not_undo_a_payment_that_went_through(): void
    {
        $subscription = $this->activeSubscription();
        Transaction::create([
            'provider_transaction_id' => 'pi_failed',
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'subscription_id' => $subscription->id,
            'amount' => 9.99,
            'status' => 'succeeded',
            'paid_at' => now(),
        ]);

        $this->mockWebhookEvent($this->invoiceFailedEvent('subscription_cycle'));

        $this->postWebhook([])->assertOk();

        $this->assertSame('active', $subscription->fresh()->status);
        $this->assertDatabaseHas('transactions', ['provider_transaction_id' => 'pi_failed', 'status' => 'succeeded']);
    }

    public function test_a_late_paid_event_does_not_undo_a_refund(): void
    {
        $subscription = $this->activeSubscription();
        Transaction::create([
            'provider_transaction_id' => 'pi_in_refunded',
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'subscription_id' => $subscription->id,
            'amount' => 9.99,
            'status' => 'refunded',
            'refunded_amount' => 9.99,
            'paid_at' => now(),
        ]);

        $this->mockWebhookEvent($this->invoicePaidEvent('in_refunded', [
            'lines' => ['data' => [['period' => ['start' => now()->timestamp, 'end' => now()->addMonth()->timestamp]]]],
        ]));

        $this->postWebhook([])->assertOk();

        $this->assertDatabaseHas('transactions', ['provider_transaction_id' => 'pi_in_refunded', 'status' => 'refunded', 'refunded_amount' => 9.99]);
    }

    public function test_a_late_update_from_before_the_end_does_not_reopen_an_ended_subscription(): void
    {
        $subscription = $this->activeSubscription();
        $endedAt = now()->subMinutes(5);

        $this->mockWebhookEvents(
            $this->subscriptionEvent('customer.subscription.deleted', $endedAt->timestamp, [
                'status' => 'canceled', 'canceled_at' => $endedAt->timestamp, 'ended_at' => $endedAt->timestamp,
            ]),
            // A delivery of an older "updated" event, retried after the end.
            $this->subscriptionEvent('customer.subscription.updated', $endedAt->copy()->subMinutes(10)->timestamp, [
                'status' => 'active', 'cancel_at_period_end' => false,
            ]),
        );
        $this->postWebhook([])->assertOk();
        $this->postWebhook([])->assertOk();

        $this->assertSame('canceled', $subscription->fresh()->status);
        $this->assertFalse($subscription->fresh()->grantsAccess());
    }

    public function test_a_late_update_does_not_reopen_a_subscription_we_ended_ourselves(): void
    {
        // Ended by us (a new checkout or a closed account), before any Stripe event was applied.
        $subscription = $this->activeSubscription(['status' => 'canceled', 'canceled_at' => now(), 'ends_at' => now()]);

        $this->mockWebhookEvents($this->subscriptionEvent('customer.subscription.updated', now()->subMinutes(3)->timestamp, [
            'status' => 'past_due', 'cancel_at_period_end' => false,
        ]));
        $this->postWebhook([])->assertOk();

        $this->assertSame('canceled', $subscription->fresh()->status);
    }

    public function test_an_older_update_arriving_after_a_newer_one_is_ignored(): void
    {
        Notification::fake();
        $subscription = $this->activeSubscription();
        $cancelAt = now()->subMinutes(2)->timestamp;
        $resumeAt = now()->subMinute()->timestamp;

        // The resume is delivered first, the cancel just before it arrives late.
        $this->mockWebhookEvents(
            $this->subscriptionEvent('customer.subscription.updated', $resumeAt, ['cancel_at_period_end' => false]),
            $this->subscriptionEvent('customer.subscription.updated', $cancelAt, ['cancel_at_period_end' => true]),
        );
        $this->postWebhook([])->assertOk();
        $this->postWebhook([])->assertOk();

        $this->assertFalse($subscription->fresh()->cancel_at_period_end, 'Stripe will renew: the plan must not show as canceling');
        Notification::assertNothingSent();
    }

    private function mockWebhookEvents(Event ...$events): void
    {
        $this->mock(StripeService::class, function (MockInterface $mock) use ($events): void {
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('constructEvent')->times(count($events))->andReturn(...$events);
        });
    }

    /**
     * @param  array<string, mixed>  $subscription
     */
    private function subscriptionEvent(string $type, int $createdAt, array $subscription): Event
    {
        return Event::constructFrom([
            'id' => 'evt_'.$type.'_'.$createdAt,
            'type' => $type,
            'created' => $createdAt,
            'data' => ['object' => array_merge([
                'id' => 'sub_1',
                'object' => 'subscription',
                'status' => 'active',
                'cancel_at_period_end' => false,
                'items' => ['data' => [[
                    'current_period_start' => now()->subMonth()->timestamp,
                    'current_period_end' => now()->addMonth()->timestamp,
                ]]],
            ], $subscription)],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function activeSubscription(array $attributes = []): Subscription
    {
        return Subscription::create(array_merge([
            'user_id' => $this->user->id,
            'plan_id' => $this->plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_1',
            'status' => 'active',
            'current_period_start' => now()->subMonth(),
            'current_period_end' => now()->addDay(),
        ], $attributes));
    }

    private function invoiceFailedEvent(string $billingReason): Event
    {
        return Event::constructFrom([
            'id' => 'evt_failed_'.$billingReason,
            'type' => 'invoice.payment_failed',
            'data' => ['object' => [
                'id' => 'in_failed',
                'subscription' => 'sub_1',
                'payment_intent' => 'pi_failed',
                'billing_reason' => $billingReason,
                'amount_due' => 999,
                'currency' => 'usd',
            ]],
        ]);
    }

    /**
     * @param  array<string, mixed>  $invoice
     */
    private function invoicePaidEvent(string $id, array $invoice): Event
    {
        return Event::constructFrom([
            'id' => 'evt_'.$id,
            'type' => 'invoice.paid',
            'data' => ['object' => array_merge([
                'id' => $id,
                'subscription' => 'sub_1',
                'payment_intent' => 'pi_'.$id,
                'amount_paid' => 999,
                'currency' => 'usd',
                'period_start' => now()->subMonth()->timestamp,
                'period_end' => now()->addMinute()->timestamp,
            ], $invoice)],
        ]);
    }

    private function mockWebhookEvent(Event $event): void
    {
        $this->mock(StripeService::class, function (MockInterface $mock) use ($event): void {
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('constructEvent')->once()->andReturn($event);
            $mock->shouldReceive('retrievePaymentIntent')->andReturnUsing(fn (string $id): PaymentIntent => PaymentIntent::constructFrom(['id' => $id]));
        });
    }

    public function test_webhook_rejects_invalid_signature(): void
    {
        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('constructEvent')->once()->andThrow(
                new SignatureVerificationException('Signature verification failed'),
            );
        });

        $this->postWebhook([])->assertStatus(400);
    }

    public function test_checkout_completed_with_an_unexpanded_latest_invoice_does_not_fail(): void
    {
        // Since API 2025-03-31 an invoice has no payment_intent, so latest_invoice comes back as an id only.
        $sessionData = [
            'id' => 'cs_plain_invoice',
            'client_reference_id' => (string) $this->user->id,
            'metadata' => ['user_id' => (string) $this->user->id, 'plan_id' => (string) $this->plan->id],
            'customer' => 'cus_plain',
            'currency' => 'usd',
            'amount_total' => 999,
            'payment_intent' => null,
            'subscription' => [
                'id' => 'sub_plain_invoice',
                'latest_invoice' => 'in_plain',
                'current_period_start' => now()->timestamp,
                'current_period_end' => now()->addMonth()->timestamp,
                'cancel_at_period_end' => false,
                'items' => ['data' => [['price' => ['id' => 'price_1', 'product' => 'prod_1']]]],
            ],
        ];

        $this->mock(StripeService::class, function (MockInterface $mock) use ($sessionData): void {
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('constructEvent')->once()->andReturn(Event::constructFrom([
                'id' => 'evt_plain_invoice',
                'type' => 'checkout.session.completed',
                'data' => ['object' => $sessionData],
            ]));
            $mock->shouldReceive('retrieveSession')->once()->andReturn(Session::constructFrom($sessionData));
            $mock->shouldReceive('findPaymentIntentBySession')->once()->with('cs_plain_invoice', 'cus_plain')->andReturnNull();
        });

        $this->postWebhook([])->assertOk();

        $this->assertDatabaseHas('subscriptions', ['provider_subscription_id' => 'sub_plain_invoice', 'status' => 'active']);
    }

    public function test_a_payment_recorded_by_checkout_and_by_the_webhook_stays_one_row_and_never_goes_back(): void
    {
        $subscription = Subscription::create([
            'user_id' => $this->user->id, 'plan_id' => $this->plan->id, 'platform' => 'stripe',
            'provider_subscription_id' => 'sub_once', 'status' => 'active',
            'current_period_start' => now(), 'current_period_end' => now()->addMonth(),
        ]);

        // invoice.paid got there first.
        Transaction::recordForProvider('pi_once', [
            'user_id' => $this->user->id, 'plan_id' => $this->plan->id, 'subscription_id' => $subscription->id,
            'amount' => 9.99, 'currency' => 'usd', 'status' => 'succeeded', 'paid_at' => now(),
        ]);

        // Then our checkout writes what it saw before the 3D Secure step finished.
        DB::transaction(fn () => Transaction::recordForProvider('pi_once', [
            'user_id' => $this->user->id, 'plan_id' => $this->plan->id, 'subscription_id' => $subscription->id,
            'amount' => 9.99, 'currency' => 'usd', 'status' => 'pending', 'paid_at' => null,
        ]));

        $this->assertSame(1, Transaction::where('provider_transaction_id', 'pi_once')->count());
        $this->assertDatabaseHas('transactions', ['provider_transaction_id' => 'pi_once', 'status' => 'succeeded']);

        // The database itself refuses a second row for the same payment.
        $this->expectException(UniqueConstraintViolationException::class);
        Transaction::create(['provider_transaction_id' => 'pi_once', 'user_id' => $this->user->id, 'amount' => 9.99, 'currency' => 'usd', 'status' => 'succeeded']);
    }
}
