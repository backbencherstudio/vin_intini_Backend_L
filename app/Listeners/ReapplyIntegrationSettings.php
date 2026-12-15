<?php

namespace App\Listeners;

use App\Services\Settings\IntegrationSettingsService;
use Laravel\Octane\Events\RequestReceived;

/**
 * Octane boots the app once per worker and each worker keeps its own config. Load the keys stored
 * in the admin settings again when they changed since (an admin saved new Stripe or mail keys in
 * another worker) or were never loaded (the database was down when the worker booted).
 *
 * Registered after Octane's own listeners: before them, the database and cache still belong to the
 * previous request, which has been torn down, so the settings could not be read. By then the
 * request has its own copy of the config, so the keys go into the worker's config as well, where
 * every later request copies them from.
 */
class ReapplyIntegrationSettings
{
    public function handle(RequestReceived $event): void
    {
        $event->sandbox->make(IntegrationSettingsService::class)
            ->refreshIfStale(workerConfig: $event->app->make('config'));
    }
}
