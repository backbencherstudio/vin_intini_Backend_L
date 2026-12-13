<?php

namespace App\Services\Settings;

use App\Jobs\PrepareStripeAccount;
use App\Models\IntegrationSetting;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class IntegrationSettingsService
{
    /**
     * Map integration setting keys to their config paths.
     */
    private const CONFIG_MAP = [
        'google_client_id' => 'services.google.client_id',
        'google_client_secret' => 'services.google.client_secret',
        'google_redirect_uri' => 'services.google.redirect',
        'apple_client_id' => 'services.apple.client_id',
        'apple_client_id_ios' => 'services.apple.client_id_ios',
        'apple_team_id' => 'services.apple.team_id',
        'apple_key_id' => 'services.apple.key_id',
        'apple_private_key' => 'services.apple.private_key',
        'apple_redirect_uri' => 'services.apple.redirect',
        'stripe_public_key' => 'services.stripe.key',
        'stripe_secret_key' => 'services.stripe.secret',
        'stripe_webhook_secret' => 'services.stripe.webhook_secret',
        'revenuecat_api_key' => 'revenuecat.api_key',
        'revenuecat_project_id' => 'revenuecat.project_id',
        'revenuecat_app_id_ios' => 'revenuecat.app_id_ios',
        'revenuecat_app_id_android' => 'revenuecat.app_id_android',
        'revenuecat_webhook_secret' => 'revenuecat.webhook_secret',
        'revenuecat_api_base_url' => 'revenuecat.base_url',
        'revenuecat_app_user_id_strategy' => 'revenuecat.app_user_id_strategy',
        'mail_mailer' => 'mail.default',
        'mail_host' => 'mail.mailers.smtp.host',
        'mail_port' => 'mail.mailers.smtp.port',
        'mail_username' => 'mail.mailers.smtp.username',
        'mail_password' => 'mail.mailers.smtp.password',
        'mail_encryption' => 'mail.mailers.smtp.encryption',
        'mail_from_address' => 'mail.from.address',
        'mail_from_name' => 'mail.from.name',
        'pusher_app_id' => 'broadcasting.connections.pusher.app_id',
        'pusher_app_key' => 'broadcasting.connections.pusher.key',
        'pusher_app_secret' => 'broadcasting.connections.pusher.secret',
        'pusher_app_cluster' => 'broadcasting.connections.pusher.options.cluster',
        'broadcast_driver' => 'broadcasting.default',
        'reverb_app_id' => 'broadcasting.connections.reverb.app_id',
        'reverb_app_key' => 'broadcasting.connections.reverb.key',
        'reverb_app_secret' => 'broadcasting.connections.reverb.secret',
        'reverb_host' => 'broadcasting.connections.reverb.options.host',
        'reverb_port' => 'broadcasting.connections.reverb.options.port',
        'reverb_scheme' => 'broadcasting.connections.reverb.options.scheme',
    ];

    /**
     * Settings that should be masked when returned to the admin panel.
     */
    private const SECRET_KEYS = [
        'google_client_secret',
        'apple_private_key',
        'stripe_secret_key',
        'stripe_webhook_secret',
        'revenuecat_api_key',
        'revenuecat_webhook_secret',
        'mail_password',
        'pusher_app_secret',
        'reverb_app_secret',
    ];

    private const ENV_MAP = [
        'pusher_app_id' => 'PUSHER_APP_ID',
        'pusher_app_key' => 'PUSHER_APP_KEY',
        'pusher_app_secret' => 'PUSHER_APP_SECRET',
        'pusher_app_cluster' => 'PUSHER_APP_CLUSTER',
        'broadcast_driver' => 'BROADCAST_CONNECTION',
        'reverb_app_id' => 'REVERB_APP_ID',
        'reverb_app_key' => 'REVERB_APP_KEY',
        'reverb_app_secret' => 'REVERB_APP_SECRET',
        'reverb_host' => 'REVERB_HOST',
        'reverb_port' => 'REVERB_PORT',
        'reverb_scheme' => 'REVERB_SCHEME',
        'stripe_public_key' => 'STRIPE_KEY',
    ];

    private const CACHE_KEY = 'integration_settings';

    /** Changes on every save, so every running process can tell its copy of the settings is old. */
    private const VERSION_CACHE_KEY = 'integration_settings_version';

    /** How often a long-running process looks for a newer version of the settings. */
    private const STALE_CHECK_SECONDS = 5;

    /**
     * Octane and queue workers boot once and then run for days, each with its own copy of the
     * config. These track what this process loaded, so that a key an admin saves (or a database
     * that was down at boot) reaches every worker without a restart. Process-wide on purpose:
     * the settings are the same for every request.
     */
    private static bool $overridesApplied = false;

    private static ?string $appliedVersion = null;

    private static float $lastStaleCheckAt = 0.0;

    /**
     * Under Octane each request reads a copy of the worker's config. While settings are applied,
     * this is the worker's own config, so the next requests' copies carry the new values too.
     */
    private ?Repository $workerConfig = null;

    /**
     * Load the stored settings again when they were never loaded in this process, or an admin
     * has saved new ones since. Costs one cache read every few seconds at most.
     *
     * Under Octane, pass the worker's config as $workerConfig: the current request has only a copy
     * of it, and a value set on the copy alone would be gone by the next request.
     */
    public function refreshIfStale(bool $overrideBroadcastDriver = true, ?Repository $workerConfig = null): void
    {
        $this->workerConfig = $workerConfig;

        try {
            $this->refresh($overrideBroadcastDriver);
        } finally {
            $this->workerConfig = null;
        }
    }

    private function refresh(bool $overrideBroadcastDriver): void
    {
        if (! self::$overridesApplied) {
            $this->applyOverrides($overrideBroadcastDriver);

            return;
        }

        if (microtime(true) - self::$lastStaleCheckAt < self::STALE_CHECK_SECONDS) {
            return;
        }

        self::$lastStaleCheckAt = microtime(true);

        if ($this->storedVersion() !== self::$appliedVersion) {
            $this->applyOverrides($overrideBroadcastDriver);
        }
    }

    private function storedVersion(): ?string
    {
        try {
            return Cache::get(self::VERSION_CACHE_KEY);
        } catch (\Throwable) {
            return self::$appliedVersion;
        }
    }

    public function all(): array
    {
        if (! $this->isMigrated()) {
            return [];
        }

        return Cache::rememberForever(self::CACHE_KEY, fn () => IntegrationSetting::query()
            ->orderBy('section')
            ->orderBy('key')
            ->get()
            ->mapWithKeys(fn (IntegrationSetting $setting): array => [$setting->key => $setting->value])
            ->all());
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $value = $this->all()[$key] ?? null;

        if ($value !== null && $value !== '') {
            return $value;
        }

        $configPath = self::CONFIG_MAP[$key] ?? null;
        if ($configPath !== null) {
            return config($configPath, $default);
        }

        return $default;
    }

    public function set(string $key, string $value, string $section): void
    {
        $previous = IntegrationSetting::where('key', $key)->value('value');

        IntegrationSetting::updateOrCreate(
            ['key' => $key],
            ['value' => $this->normalizeSecretValue($key, $value), 'section' => $section]
        );

        Cache::forget(self::CACHE_KEY);
        Cache::forever(self::VERSION_CACHE_KEY, (string) Str::uuid());
        $this->applyOverrides();
        // Under Octane the line above only changed this request's copy of the config: make this
        // worker load the new settings for good on its next request, like every other worker.
        self::$appliedVersion = null;
        self::$lastStaleCheckAt = 0.0;
        $this->syncToEnv($key, $value);

        // A new Stripe account (going live): set up its plans and webhook without anything else to do.
        // Delayed a little so the other keys saved in the same form are stored first.
        if ($key === 'stripe_secret_key' && $value !== '' && $this->normalizeSecretValue($key, $value) !== $previous) {
            PrepareStripeAccount::dispatch()->delay(now()->addSeconds(10));
        }
    }

    /**
     * Apply all stored settings on top of the loaded config values.
     * This is called at application boot so Stripe, Socialite, Mail and Pusher
     * pick up the admin-configured credentials automatically. Empty or
     * null values are skipped so the config-file / .env defaults remain
     * in effect as a fallback.
     */
    public function applyOverrides(bool $overrideBroadcastDriver = true): void
    {
        if (! $this->isMigrated()) {
            return;
        }

        try {
            // Read first: a save during the load then shows up as a newer version next time.
            $version = $this->storedVersion();
            $settings = $this->all();
        } catch (\Throwable) {
            // Database is unavailable: keep the config-file / .env defaults.
            return;
        }

        self::$overridesApplied = true;
        self::$appliedVersion = $version;

        foreach ($settings as $key => $value) {
            if ($value === null || $value === '' || ! isset(self::CONFIG_MAP[$key])) {
                continue;
            }

            // The database is the single source of truth: any non-empty value
            // stored in integration_settings overrides the corresponding
            // env()-based default from the config files. Empty strings fall
            // back to the config file defaults (and thus .env) instead.
            $this->put(self::CONFIG_MAP[$key], $this->normalizeSecretValue($key, $value));
        }

        if (! empty($settings['pusher_app_cluster'])) {
            $this->put('broadcasting.connections.pusher.options.host', 'api-'.$settings['pusher_app_cluster'].'.pusher.com');
        }

        // Mirror Reverb connection settings into the Reverb server/app configuration.
        $reverbAppMap = [
            'reverb_app_id' => 'reverb.apps.apps.0.app_id',
            'reverb_app_key' => 'reverb.apps.apps.0.key',
            'reverb_app_secret' => 'reverb.apps.apps.0.secret',
            'reverb_host' => 'reverb.apps.apps.0.options.host',
            'reverb_port' => 'reverb.apps.apps.0.options.port',
            'reverb_scheme' => 'reverb.apps.apps.0.options.scheme',
        ];
        foreach ($reverbAppMap as $settingKey => $configKey) {
            if (! empty($settings[$settingKey])) {
                $this->put($configKey, $settings[$settingKey]);
            }
        }
        if (! empty($settings['reverb_host'])) {
            $this->put('reverb.servers.reverb.hostname', $settings['reverb_host']);
        }
        if (! empty($settings['reverb_scheme'])) {
            $useTls = strtolower((string) $settings['reverb_scheme']) === 'https';
            $this->put('broadcasting.connections.reverb.options.useTLS', $useTls);
            $this->put('reverb.apps.apps.0.options.useTLS', $useTls);
        }

        $hasReverbCreds = ! empty($settings['reverb_app_id'])
            && ! empty($settings['reverb_app_key'])
            && ! empty($settings['reverb_app_secret']);
        $hasPusherCreds = ! empty($settings['pusher_app_id'])
            && ! empty($settings['pusher_app_key'])
            && ! empty($settings['pusher_app_secret']);

        if ($overrideBroadcastDriver) {
            $configuredDriver = strtolower(trim((string) ($settings['broadcast_driver'] ?? '')));
            if ($configuredDriver === 'reverb' && $hasReverbCreds) {
                $this->put('broadcasting.default', 'reverb');
            } elseif ($configuredDriver === 'pusher' && $hasPusherCreds) {
                $this->put('broadcasting.default', 'pusher');
            } elseif (in_array($configuredDriver, ['log', 'null'], true)) {
                $this->put('broadcasting.default', $configuredDriver);
            } elseif ($hasReverbCreds) {
                $this->put('broadcasting.default', 'reverb');
            } elseif ($hasPusherCreds) {
                $this->put('broadcasting.default', 'pusher');
            }
        }
    }

    /**
     * Set a config value for this request and, under Octane, for the worker's later requests too.
     */
    private function put(string $key, mixed $value): void
    {
        config()->set($key, $value);

        if ($this->workerConfig !== null && $this->workerConfig !== config()) {
            $this->workerConfig->set($key, $value);
        }
    }

    /**
     * All settings grouped by section with secrets masked.
     */
    public function maskedBySection(): array
    {
        return IntegrationSetting::query()
            ->orderBy('section')
            ->orderBy('id')
            ->get()
            ->groupBy('section')
            ->map(fn ($settings) => $settings->map(fn (IntegrationSetting $setting): array => [
                'key' => $setting->key,
                'value' => $this->mask($setting->key, $setting->value),
            ])->values())
            ->all();
    }

    public function isSecret(string $key): bool
    {
        return in_array($key, self::SECRET_KEYS, true);
    }

    /**
     * Rebuild a collapsed PEM (line breaks stripped to spaces, or escaped) into
     * a valid 64-char-per-line key so openssl_pkey_get_private() can parse it.
     */
    private function normalizeSecretValue(string $key, string $value): string
    {
        if ($key !== 'apple_private_key' || $value === '') {
            return $value;
        }

        $pem = str_replace(['\\r\\n', '\\r', '\\n'], "\n", $value);
        $pem = preg_replace('/\r\n?/', "\n", $pem) ?? $pem;

        if (preg_match('/^\s*-----BEGIN ([^-]+)-----\s*(.*?)\s*-----END ([^-]+)-----\s*$/s', $pem, $m)) {
            $block = preg_replace('/\s+/', '', $m[2]) ?? $m[2];

            return "-----BEGIN {$m[1]}-----\n".chunk_split($block, 64, "\n")."-----END {$m[1]}-----\n";
        }

        return $value;
    }

    private function mask(string $key, ?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! $this->isSecret($key)) {
            return $value;
        }

        if (strlen($value) <= 8) {
            return '••••••••';
        }

        return substr($value, 0, 4).'••••••••'.substr($value, -4);
    }

    private function isMigrated(): bool
    {
        try {
            return Schema::hasTable('integration_settings');
        } catch (\Throwable) {
            return false;
        }
    }

    private function syncToEnv(string $key, string $value): void
    {
        if (app()->runningUnitTests() || app()->environment('testing')) {
            return;
        }

        $envKey = self::ENV_MAP[$key] ?? null;
        if (! $envKey) {
            return;
        }

        $paths = [
            base_path('.env'),
            base_path('../vin_intini_web_frontend/.env'),
            base_path('../vin_intini_frontend/.env'),
            '/var/www/vin_intini_frontend/.env',
        ];

        foreach ($paths as $path) {
            if (! file_exists($path) || ! is_writable($path)) {
                continue;
            }

            $content = file_get_contents($path);
            if ($content === false) {
                continue;
            }

            $isFrontend = str_contains($path, 'frontend');
            $frontendKeys = [
                'PUSHER_APP_KEY',
                'PUSHER_APP_CLUSTER',
                'REVERB_APP_KEY',
                'REVERB_HOST',
                'REVERB_PORT',
                'REVERB_SCHEME',
                'BROADCAST_CONNECTION',
                'STRIPE_KEY',
            ];
            if ($isFrontend && ! in_array($envKey, $frontendKeys, true)) {
                continue;
            }

            $targetKey = $isFrontend
                ? ($envKey === 'BROADCAST_CONNECTION' ? 'NEXT_PUBLIC_BROADCAST_DRIVER' : 'NEXT_PUBLIC_'.$envKey)
                : $envKey;

            $pattern = "/^{$targetKey}=(.*)$/m";
            if (preg_match($pattern, $content)) {
                $content = preg_replace($pattern, "{$targetKey}={$value}", $content);
            } else {
                $content = rtrim($content)."\n{$targetKey}={$value}\n";
            }

            file_put_contents($path, $content, LOCK_EX);
        }

        $driverToWrite = null;
        if (str_starts_with($key, 'reverb_') && $value !== '') {
            $driverToWrite = 'reverb';
        } elseif (str_starts_with($key, 'pusher_') && $value !== '' && empty($this->all()['reverb_app_key'])) {
            $driverToWrite = 'pusher';
        }

        if ($driverToWrite !== null) {
            $backendEnv = base_path('.env');
            if (file_exists($backendEnv) && is_writable($backendEnv)) {
                $content = file_get_contents($backendEnv);
                if ($content !== false && ! preg_match('/^BROADCAST_CONNECTION='.$driverToWrite.'$/m', $content)) {
                    $pattern = '/^BROADCAST_CONNECTION=(.*)$/m';
                    if (preg_match($pattern, $content)) {
                        $content = preg_replace($pattern, 'BROADCAST_CONNECTION='.$driverToWrite, $content);
                    } else {
                        $content = rtrim($content)."\nBROADCAST_CONNECTION={$driverToWrite}\n";
                    }
                    file_put_contents($backendEnv, $content, LOCK_EX);
                }
            }
        }
    }
}
