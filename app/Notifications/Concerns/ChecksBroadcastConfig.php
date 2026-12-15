<?php

declare(strict_types=1);

namespace App\Notifications\Concerns;

use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Testing\Fakes\NotificationFake;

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

    /**
     * Determine whether Firebase Cloud Messaging credentials exist and are valid.
     */
    protected function hasValidFcmConfig(): bool
    {
        if (Notification::getFacadeRoot() instanceof NotificationFake) {
            return true;
        }

        $credentials = config('firebase.projects.app.credentials');

        if (is_array($credentials)) {
            return ! empty($credentials['project_id']);
        }

        if (! is_string($credentials) || trim($credentials) === '') {
            return false;
        }

        $trimmed = trim($credentials);
        if (str_starts_with($trimmed, '{')) {
            $decoded = json_decode($trimmed, true);

            return is_array($decoded) && ! empty($decoded['project_id']);
        }

        $path = is_file($trimmed) ? $trimmed : base_path($trimmed);
        if (! is_file($path) || ! is_readable($path)) {
            return false;
        }

        $contents = @file_get_contents($path);
        if (! is_string($contents) || $contents === '') {
            return false;
        }

        $decoded = json_decode($contents, true);

        return is_array($decoded) && ! empty($decoded['project_id']);
    }

    /**
     * Determine whether FCM notifications can be dispatched for this notifiable.
     */
    protected function canSendFcm(object $notifiable): bool
    {
        return $this->hasValidFcmConfig()
            && method_exists($notifiable, 'routeNotificationForFcm')
            && $notifiable->routeNotificationForFcm($this) !== [];
    }
}
