<?php

namespace App\Listeners;

use App\Services\Settings\IntegrationSettingsService;
use Laravel\Octane\Events\RequestReceived;

/**
 * Octane boots the app once per worker and each worker keeps its own config. Load the keys stored
 * in the admin settings again when they changed since (an admin saved new Stripe or mail keys in
 * another worker) or were never loaded (the database was down when the worker booted).
 *
 * Registered before Octane's own listeners, while the request still shares the worker's config,
 * so the keys are loaded once for the whole worker and not for one request only.
 */
class ReapplyIntegrationSettings
{
    public function handle(RequestReceived $event): void
    {
        $event->app->make(IntegrationSettingsService::class)->refreshIfStale();
    }
}
