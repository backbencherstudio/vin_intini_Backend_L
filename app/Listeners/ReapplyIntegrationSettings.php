<?php

namespace App\Listeners;

use App\Services\Settings\IntegrationSettingsService;
use Laravel\Octane\Events\RequestReceived;

/**
 * Octane boots the app once per worker. If the database was unreachable at that moment, the Stripe
 * and mail keys stored in the admin settings were never loaded: load them on the next request.
 *
 * Registered before Octane's own listeners, while the request still shares the worker's config,
 * so the keys are loaded once for the whole worker and not for one request only.
 */
class ReapplyIntegrationSettings
{
    public function handle(RequestReceived $event): void
    {
        $event->app->make(IntegrationSettingsService::class)->applyOverridesIfMissing();
    }
}
