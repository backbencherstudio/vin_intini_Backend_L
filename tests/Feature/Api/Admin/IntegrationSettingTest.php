<?php

namespace Tests\Feature\Api\Admin;

use App\Listeners\ReapplyIntegrationSettings;
use App\Models\IntegrationSetting;
use App\Models\User;
use App\Services\Settings\IntegrationSettingsService;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Octane\Events\RequestReceived;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class IntegrationSettingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::create(['name' => 'admin', 'guard_name' => 'api']);
        $this->admin = User::factory()->create();
        $this->admin->assignRole($role);
    }

    public function test_admin_can_view_integration_settings(): void
    {
        IntegrationSetting::create(['key' => 'stripe_secret_key', 'value' => 'sk_live_1234567890abcdef', 'section' => 'Stripe']);

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/integrations')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.Stripe.0.key', 'stripe_secret_key')
            ->assertJsonPath('data.Stripe.0.value', 'sk_l••••••••cdef');
    }

    public function test_unauthorized_users_cannot_view_integration_settings(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'api')
            ->getJson('/api/admin/integrations')
            ->assertForbidden();
    }

    public function test_admin_can_update_integration_settings(): void
    {
        IntegrationSetting::create(['key' => 'stripe_secret_key', 'value' => 'old', 'section' => 'Stripe']);
        IntegrationSetting::create(['key' => 'google_client_id', 'value' => 'old-id', 'section' => 'Google OAuth']);

        $this->actingAs($this->admin, 'api')
            ->postJson('/api/admin/integrations', [
                'settings' => [
                    'stripe_secret_key' => 'sk_live_new',
                    'google_client_id' => 'new-id',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('integration_settings', ['key' => 'stripe_secret_key', 'value' => 'sk_live_new']);
        $this->assertDatabaseHas('integration_settings', ['key' => 'google_client_id', 'value' => 'new-id']);
    }

    public function test_blank_secret_value_keeps_existing_value(): void
    {
        IntegrationSetting::create(['key' => 'stripe_secret_key', 'value' => 'sk_live_keep', 'section' => 'Stripe']);

        $this->actingAs($this->admin, 'api')
            ->postJson('/api/admin/integrations', [
                'settings' => [
                    'stripe_secret_key' => '',
                ],
            ])
            ->assertOk();

        $this->assertDatabaseHas('integration_settings', ['key' => 'stripe_secret_key', 'value' => 'sk_live_keep']);
    }

    public function test_non_secret_blank_value_clears_the_setting(): void
    {
        IntegrationSetting::create(['key' => 'google_redirect_uri', 'value' => 'http://old', 'section' => 'Google OAuth']);

        $this->actingAs($this->admin, 'api')
            ->postJson('/api/admin/integrations', [
                'settings' => [
                    'google_redirect_uri' => '',
                ],
            ])
            ->assertOk();

        $this->assertDatabaseHas('integration_settings', ['key' => 'google_redirect_uri', 'value' => '']);
    }

    public function test_stored_settings_override_config_at_boot(): void
    {
        IntegrationSetting::create(['key' => 'google_client_id', 'value' => 'db-client-id', 'section' => 'Google OAuth']);

        Cache::forget('integration_settings');

        app(IntegrationSettingsService::class)->applyOverrides();

        $this->assertEquals('db-client-id', config('services.google.client_id'));
    }

    public function test_revenuecat_settings_override_config_at_boot(): void
    {
        IntegrationSetting::create(['key' => 'revenuecat_api_key', 'value' => 'rc_live_db', 'section' => 'RevenueCat']);

        Cache::forget('integration_settings');

        app(IntegrationSettingsService::class)->applyOverrides();

        $this->assertEquals('rc_live_db', config('revenuecat.api_key'));
    }

    public function test_facebook_is_fully_removed(): void
    {
        $reflection = new \ReflectionClass(IntegrationSettingsService::class);
        $map = $reflection->getConstant('CONFIG_MAP');

        foreach (array_keys($map) as $key) {
            $this->assertStringNotContainsString('facebook', $key);
        }

        $this->assertDatabaseMissing('integration_settings', ['key' => 'facebook_client_id']);
        $this->assertDatabaseMissing('integration_settings', ['key' => 'facebook_client_secret']);
    }

    public function test_collapsed_apple_private_key_is_rebuilt_when_stored(): void
    {
        $collapsed = '-----BEGIN PRIVATE KEY----- MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgLRq8a+YlK3hwkJGq Ycz7dqCGEyt8h+oSxG9IPrWdKfehRANCAAQ83nMExX9BL56IS7lZwhM2NkIrw4H5 j3E31i6Se0jMo1QNuzXaOiKObJjo9MEicRIerN51C4FO/X3u0h/qpzHl -----END PRIVATE KEY-----';

        IntegrationSetting::create(['key' => 'apple_private_key', 'value' => 'old', 'section' => 'Apple OAuth']);

        $this->actingAs($this->admin, 'api')
            ->postJson('/api/admin/integrations', [
                'settings' => [
                    'apple_private_key' => $collapsed,
                ],
            ])
            ->assertOk();

        $stored = IntegrationSetting::where('key', 'apple_private_key')->first()->value;

        $this->assertStringStartsWith("-----BEGIN PRIVATE KEY-----\n", $stored);
        $this->assertStringEndsWith("-----END PRIVATE KEY-----\n", $stored);
        $this->assertStringNotContainsString('-----BEGIN PRIVATE KEY----- -----END PRIVATE KEY-----', $stored);

        $lines = explode("\n", $stored);
        foreach ($lines as $i => $line) {
            if (in_array($line, ['', '-----BEGIN PRIVATE KEY-----', '-----END PRIVATE KEY-----'], true)) {
                continue;
            }

            $this->assertLessThanOrEqual(64, strlen($line), "Line {$i} exceeds 64 chars");
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9+\/=]+$/', $line, "Line {$i} is not base64");
        }

        $this->assertCount(5, array_filter($lines, fn ($line): bool => $line !== ''));

        $this->assertNotFalse(openssl_pkey_get_private($stored));
    }

    public function test_collapsed_apple_private_key_is_rebuilt_when_applied_at_boot(): void
    {
        $collapsed = '-----BEGIN PRIVATE KEY----- MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgLRq8a+YlK3hwkJGq Ycz7dqCGEyt8h+oSxG9IPrWdKfehRANCAAQ83nMExX9BL56IS7lZwhM2NkIrw4H5 j3E31i6Se0jMo1QNuzXaOiKObJjo9MEicRIerN51C4FO/X3u0h/qpzHl -----END PRIVATE KEY-----';

        IntegrationSetting::create(['key' => 'apple_private_key', 'value' => $collapsed, 'section' => 'Apple OAuth']);

        Cache::forget('integration_settings');

        app(IntegrationSettingsService::class)->applyOverrides();

        $key = config('services.apple.private_key');

        $this->assertStringStartsWith("-----BEGIN PRIVATE KEY-----\n", $key);
        $this->assertStringEndsWith("-----END PRIVATE KEY-----\n", $key);
        $this->assertNotFalse(openssl_pkey_get_private($key));
    }

    public function test_admin_can_view_and_update_pusher_integration_settings(): void
    {
        IntegrationSetting::updateOrCreate(['key' => 'pusher_app_id'], ['value' => '2076168', 'section' => 'Pusher']);
        IntegrationSetting::updateOrCreate(['key' => 'pusher_app_key'], ['value' => 'b317efddf3bcedbd0d81', 'section' => 'Pusher']);
        IntegrationSetting::updateOrCreate(['key' => 'pusher_app_secret'], ['value' => 'a782b1febb8c9c9448d7', 'section' => 'Pusher']);
        IntegrationSetting::updateOrCreate(['key' => 'pusher_app_cluster'], ['value' => 'mt1', 'section' => 'Pusher']);
        IntegrationSetting::updateOrCreate(['key' => 'broadcast_driver'], ['value' => '', 'section' => 'Reverb']);
        IntegrationSetting::updateOrCreate(['key' => 'reverb_app_key'], ['value' => '', 'section' => 'Reverb']);

        $response = $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/integrations')
            ->assertOk()
            ->assertJsonPath('success', true);

        // Secret should be masked
        $this->assertEquals('a782••••••••48d7', $response->json('data.Pusher.2.value'));

        // Admin updates credentials
        $this->actingAs($this->admin, 'api')
            ->postJson('/api/admin/integrations', [
                'settings' => [
                    'pusher_app_id' => '9999999',
                    'pusher_app_key' => 'new_key',
                    'pusher_app_secret' => '', // blank means keep existing
                    'pusher_app_cluster' => 'eu',
                ],
            ])
            ->assertOk();

        $this->assertDatabaseHas('integration_settings', ['key' => 'pusher_app_id', 'value' => '9999999']);
        $this->assertDatabaseHas('integration_settings', ['key' => 'pusher_app_key', 'value' => 'new_key']);
        $this->assertDatabaseHas('integration_settings', ['key' => 'pusher_app_secret', 'value' => 'a782b1febb8c9c9448d7']);
        $this->assertDatabaseHas('integration_settings', ['key' => 'pusher_app_cluster', 'value' => 'eu']);

        // Check overrides
        Cache::forget('integration_settings');
        app(IntegrationSettingsService::class)->applyOverrides();
        $this->assertEquals('9999999', config('broadcasting.connections.pusher.app_id'));
        $this->assertEquals('new_key', config('broadcasting.connections.pusher.key'));
        $this->assertEquals('eu', config('broadcasting.connections.pusher.options.cluster'));
        $this->assertEquals('pusher', config('broadcasting.default'));
    }

    public function test_admin_can_view_and_update_reverb_integration_settings(): void
    {
        IntegrationSetting::updateOrCreate(['key' => 'broadcast_driver'], ['value' => 'reverb', 'section' => 'Reverb']);
        IntegrationSetting::updateOrCreate(['key' => 'reverb_app_id'], ['value' => '100001', 'section' => 'Reverb']);
        IntegrationSetting::updateOrCreate(['key' => 'reverb_app_key'], ['value' => 'reverb_pub_key', 'section' => 'Reverb']);
        IntegrationSetting::updateOrCreate(['key' => 'reverb_app_secret'], ['value' => 'reverb_secret_1234', 'section' => 'Reverb']);
        IntegrationSetting::updateOrCreate(['key' => 'reverb_host'], ['value' => '127.0.0.1', 'section' => 'Reverb']);
        IntegrationSetting::updateOrCreate(['key' => 'reverb_port'], ['value' => '8080', 'section' => 'Reverb']);
        IntegrationSetting::updateOrCreate(['key' => 'reverb_scheme'], ['value' => 'http', 'section' => 'Reverb']);

        $response = $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/integrations')
            ->assertOk()
            ->assertJsonPath('success', true);

        $reverbEntries = collect($response->json('data.Reverb'))->keyBy('key');
        $this->assertEquals('reve••••••••1234', $reverbEntries['reverb_app_secret']['value']);

        $this->actingAs($this->admin, 'api')
            ->postJson('/api/admin/integrations', [
                'settings' => [
                    'broadcast_driver' => 'reverb',
                    'reverb_app_id' => '900002',
                    'reverb_app_key' => 'mindunite_reverb_key',
                    'reverb_app_secret' => '',
                    'reverb_host' => 'vini.softvenceomegaforce.cloud',
                    'reverb_port' => '443',
                    'reverb_scheme' => 'https',
                ],
            ])
            ->assertOk();

        Cache::forget('integration_settings');
        app(IntegrationSettingsService::class)->applyOverrides();

        $this->assertEquals('reverb', config('broadcasting.default'));
        $this->assertEquals('900002', config('broadcasting.connections.reverb.app_id'));
        $this->assertEquals('mindunite_reverb_key', config('broadcasting.connections.reverb.key'));
        $this->assertEquals('reverb_secret_1234', config('broadcasting.connections.reverb.secret'));
        $this->assertEquals('vini.softvenceomegaforce.cloud', config('broadcasting.connections.reverb.options.host'));
        $this->assertEquals('443', config('broadcasting.connections.reverb.options.port'));
        $this->assertTrue((bool) config('broadcasting.connections.reverb.options.useTLS'));
        $this->assertEquals('mindunite_reverb_key', config('reverb.apps.apps.0.key'));
        $this->assertEquals('vini.softvenceomegaforce.cloud', config('reverb.servers.reverb.hostname'));
    }

    public function test_settings_missed_at_boot_are_loaded_on_the_next_request(): void
    {
        IntegrationSetting::create(['key' => 'stripe_secret_key', 'value' => 'sk_test_from_settings', 'section' => 'stripe']);
        Cache::flush();

        // The worker booted while the database was down: nothing was loaded.
        config()->set('services.stripe.secret', null);
        (fn () => self::$overridesApplied = false)->call(app(IntegrationSettingsService::class));

        app(IntegrationSettingsService::class)->refreshIfStale(false);

        $this->assertSame('sk_test_from_settings', config('services.stripe.secret'));
    }

    public function test_keys_saved_in_another_worker_reach_this_one(): void
    {
        $settings = app(IntegrationSettingsService::class);
        IntegrationSetting::create(['key' => 'stripe_secret_key', 'value' => 'sk_test_old', 'section' => 'stripe']);
        Cache::flush();
        $settings->applyOverrides(false);
        $this->assertSame('sk_test_old', config('services.stripe.secret'));

        // Another worker saves a new key; this worker's config still has the old one.
        IntegrationSetting::where('key', 'stripe_secret_key')->update(['value' => 'sk_live_new']);
        Cache::forget('integration_settings');
        Cache::forever('integration_settings_version', 'saved-elsewhere');

        $this->travel(10)->seconds();
        (fn () => self::$lastStaleCheckAt = 0.0)->call($settings);
        $settings->refreshIfStale(false);

        $this->assertSame('sk_live_new', config('services.stripe.secret'));
    }

    public function test_under_octane_a_saved_key_reaches_the_worker_and_not_only_one_request(): void
    {
        $settings = app(IntegrationSettingsService::class);
        IntegrationSetting::create(['key' => 'revenuecat_webhook_secret', 'value' => 'old-secret', 'section' => 'RevenueCat']);
        Cache::flush();
        $settings->applyOverrides(false);

        // Octane gives each request a copy of the worker's config.
        $request = app();
        $workerConfig = new Repository(config()->all());
        $worker = new Application(base_path());
        $worker->instance('config', $workerConfig);
        Container::setInstance($request); // A new Application makes itself the current one.

        // An admin saves a new secret in another worker.
        IntegrationSetting::where('key', 'revenuecat_webhook_secret')->update(['value' => 'new-secret']);
        Cache::forget('integration_settings');
        Cache::forever('integration_settings_version', 'saved-elsewhere');
        $this->travel(10)->seconds();
        (fn () => self::$lastStaleCheckAt = 0.0)->call($settings);

        (new ReapplyIntegrationSettings)->handle(new RequestReceived($worker, $request, Request::create('/')));

        $this->assertSame('new-secret', config('revenuecat.webhook_secret'));
        $this->assertSame('new-secret', $workerConfig->get('revenuecat.webhook_secret'));
    }

    public function test_settings_are_reloaded_only_after_octane_has_prepared_the_request(): void
    {
        $listeners = config('octane.listeners')[RequestReceived::class];

        // Before Octane's own listeners, the database and cache still belong to the previous request.
        $this->assertSame(ReapplyIntegrationSettings::class, end($listeners));
    }
}
