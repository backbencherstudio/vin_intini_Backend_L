<?php

namespace Tests\Feature\Billing;

use App\Http\Controllers\Api\StripeWebhookController;
use App\Jobs\PrepareStripeAccount;
use App\Models\IntegrationSetting;
use App\Models\Plan;
use App\Models\User;
use App\Notifications\AdminBillingAlertNotification;
use App\Services\Billing\StripeAccountPreparer;
use App\Services\Billing\StripeService;
use App\Services\Settings\IntegrationSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;
use Stripe\Exception\InvalidRequestException;
use Stripe\Price;
use Stripe\Product;
use Stripe\WebhookEndpoint;
use Tests\TestCase;

class StripeAccountPreparerTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_URL = 'https://api.mindunite.test/api/webhooks/stripe';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://api.mindunite.test',
            'services.stripe.secret' => 'sk_test_preparer',
        ]);
        Notification::fake();
    }

    public function test_plans_without_stripe_ids_are_created_and_the_webhook_is_set_up(): void
    {
        $plan = $this->plan(['billing_rate' => 4.99]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('createProduct')->once()->andReturn(Product::constructFrom(['id' => 'prod_live']));
            $mock->shouldReceive('createPrice')->once()->with(499, 'usd', 'month', 'prod_live', Mockery::type('array'))
                ->andReturn(Price::constructFrom(['id' => 'price_live']));
            $mock->shouldReceive('webhookEndpoints')->once()->andReturn([]);
            $mock->shouldReceive('createWebhookEndpoint')->once()->with(self::WEBHOOK_URL, StripeWebhookController::EVENTS)
                ->andReturn(WebhookEndpoint::constructFrom(['id' => 'we_1', 'secret' => 'whsec_new']));
        });

        $result = app(StripeAccountPreparer::class)->prepare(false);

        $this->assertTrue($result['ready']);
        $this->assertSame('created', $result['webhook']);
        $plan->refresh();
        $this->assertSame('prod_live', $plan->stripe_product_id);
        $this->assertSame('price_live', $plan->stripe_price_id);
        $this->assertSame('whsec_new', IntegrationSetting::where('key', 'stripe_webhook_secret')->value('value'));
        $this->assertSame('whsec_new', config('services.stripe.webhook_secret'));
    }

    public function test_ids_from_another_stripe_account_are_replaced(): void
    {
        $plan = $this->plan(['stripe_product_id' => 'prod_test', 'stripe_price_id' => 'price_test']);
        $this->storeWebhookSecret();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrievePrice')->once()->with('price_test')
                ->andThrow(InvalidRequestException::factory('No such price', 404));
            $mock->shouldReceive('createProduct')->once()->andReturn(Product::constructFrom(['id' => 'prod_live']));
            $mock->shouldReceive('createPrice')->once()->andReturn(Price::constructFrom(['id' => 'price_live']));
            $mock->shouldReceive('webhookEndpoints')->once()->andReturn([$this->endpoint()]);
        });

        $result = app(StripeAccountPreparer::class)->prepare(false);

        $this->assertTrue($result['ready']);
        $this->assertSame(['Premium Monthly: created'], $result['plans']);
        $this->assertSame('price_live', $plan->fresh()->stripe_price_id);
    }

    public function test_a_price_that_does_not_match_the_plan_is_replaced(): void
    {
        $plan = $this->plan(['billing_rate' => 19.99, 'stripe_product_id' => 'prod_x', 'stripe_price_id' => 'price_old']);
        $this->storeWebhookSecret();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrievePrice')->once()->andReturn($this->price('price_old', 1998));
            $mock->shouldReceive('archivePrice')->once()->with('price_old')->andReturn(Price::constructFrom(['id' => 'price_old']));
            $mock->shouldReceive('createPrice')->once()->with(1999, 'usd', 'month', 'prod_x', Mockery::type('array'))
                ->andReturn(Price::constructFrom(['id' => 'price_new']));
            $mock->shouldReceive('webhookEndpoints')->once()->andReturn([$this->endpoint()]);
        });

        $result = app(StripeAccountPreparer::class)->prepare(false);

        $this->assertSame(['Premium Monthly: price updated'], $result['plans']);
        $this->assertSame('price_new', $plan->fresh()->stripe_price_id);
    }

    public function test_what_is_already_right_is_left_alone(): void
    {
        $this->plan(['stripe_product_id' => 'prod_x', 'stripe_price_id' => 'price_x']);
        $this->plan(['name' => 'Retired', 'status' => 'inactive']);
        $this->storeWebhookSecret();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('retrievePrice')->once()->andReturn($this->price('price_x', 499));
            $mock->shouldNotReceive('createProduct', 'createPrice', 'archivePrice', 'createWebhookEndpoint', 'updateWebhookEndpoint');
            $mock->shouldReceive('webhookEndpoints')->once()->andReturn([$this->endpoint()]);
        });

        $result = app(StripeAccountPreparer::class)->prepare(false);

        $this->assertTrue($result['ready']);
        $this->assertSame(['Premium Monthly: ready'], $result['plans']);
        $this->assertSame('ready', $result['webhook']);
    }

    public function test_an_existing_webhook_gets_the_missing_events(): void
    {
        $this->storeWebhookSecret();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('webhookEndpoints')->once()->andReturn([$this->endpoint(['invoice.paid'])]);
            $mock->shouldReceive('updateWebhookEndpoint')->once()
                ->with('we_1', Mockery::on(fn (array $events): bool => array_diff(StripeWebhookController::EVENTS, $events) === []))
                ->andReturn($this->endpoint());
        });

        $this->assertSame('events updated', app(StripeAccountPreparer::class)->prepare(false)['webhook']);
    }

    public function test_an_existing_webhook_without_a_saved_secret_is_reported_to_the_admins(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'admin', 'guard_name' => 'api']));

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('webhookEndpoints')->once()->andReturn([$this->endpoint()]);
        });

        $result = app(StripeAccountPreparer::class)->prepare();

        $this->assertFalse($result['ready']);
        $this->assertStringContainsString('signing secret is not saved', $result['problems'][0]);
        Notification::assertSentTo($admin, AdminBillingAlertNotification::class, fn ($notification): bool => $notification->event === 'stripe_setup_problem');
    }

    public function test_a_restricted_live_key_is_reported_as_live_mode(): void
    {
        config(['services.stripe.secret' => 'rk_live_restricted']);
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'admin', 'guard_name' => 'api']));
        $this->storeWebhookSecret();

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('webhookEndpoints')->once()->andReturn([$this->endpoint()]);
        });

        app(StripeAccountPreparer::class)->prepare();

        Notification::assertSentTo($admin, AdminBillingAlertNotification::class, fn ($notification): bool => $notification->event === 'stripe_ready'
            && $notification->details['stripe_mode'] === 'live');
    }

    public function test_saving_a_new_secret_key_sets_up_the_account_once(): void
    {
        Queue::fake();
        $settings = app(IntegrationSettingsService::class);

        $settings->set('stripe_secret_key', 'sk_live_new', 'Stripe');
        $settings->set('stripe_secret_key', 'sk_live_new', 'Stripe');
        $settings->set('stripe_public_key', 'pk_live_new', 'Stripe');

        Queue::assertPushed(PrepareStripeAccount::class, 1);
    }

    public function test_the_command_prints_the_result(): void
    {
        $this->storeWebhookSecret();
        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('webhookEndpoints')->once()->andReturn([$this->endpoint()]);
        });

        $this->artisan('stripe:prepare', ['--quiet-admins' => true])
            ->expectsOutputToContain('Webhook  ready')
            ->expectsOutputToContain('Stripe is ready.')
            ->assertSuccessful();
    }

    private function plan(array $attributes = []): Plan
    {
        return Plan::create([
            'name' => 'Premium Monthly',
            'billing_rate' => 4.99,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'features' => ['build_network'],
            ...$attributes,
        ]);
    }

    private function price(string $id, int $cents): Price
    {
        return Price::constructFrom([
            'id' => $id,
            'active' => true,
            'unit_amount' => $cents,
            'currency' => 'usd',
            'product' => 'prod_x',
            'recurring' => ['interval' => 'month'],
        ]);
    }

    /**
     * @param  list<string>|null  $events
     */
    private function endpoint(?array $events = null): WebhookEndpoint
    {
        return WebhookEndpoint::constructFrom([
            'id' => 'we_1',
            'url' => self::WEBHOOK_URL,
            'status' => 'enabled',
            'enabled_events' => $events ?? StripeWebhookController::EVENTS,
        ]);
    }

    private function storeWebhookSecret(): void
    {
        app(IntegrationSettingsService::class)->set('stripe_webhook_secret', 'whsec_saved', 'Stripe');
    }
}
