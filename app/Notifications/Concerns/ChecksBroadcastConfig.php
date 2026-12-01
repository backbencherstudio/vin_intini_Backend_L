<?php

declare(strict_types=1);

namespace App\Notifications\Concerns;

trait ChecksBroadcastConfig
{
    /**
     * Determine whether the active broadcaster (Reverb or Pusher) has valid credentials configured.
     */
    protected function hasValidBroadcastConfig(): bool
    {
        $driver = config('broadcasting.default');

        if ($driver === 'reverb') {
            return filled(config('broadcasting.connections.reverb.app_id'))
                && filled(config('broadcasting.connections.reverb.key'))
                && filled(config('broadcasting.connections.reverb.secret'));
        }

        if ($driver === 'pusher') {
            return filled(config('broadcasting.connections.pusher.app_id'))
                && filled(config('broadcasting.connections.pusher.key'))
                && filled(config('broadcasting.connections.pusher.secret'));
        }

        return false;
    }
}
