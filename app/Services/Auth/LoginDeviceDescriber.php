<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Jenssegers\Agent\Agent;
use Stevebauman\Location\Facades\Location;
use Throwable;

/**
 * Turns a login request into the device, browser and location people see
 * under Login Activity and in login alert emails.
 */
class LoginDeviceDescriber
{
    /** Platform names as people know them (the user-agent parser says "OS X" and "AndroidOS"). */
    private const PLATFORM_NAMES = [
        'os x' => 'macOS',
        'androidos' => 'Android',
        'android' => 'Android',
        'ios' => 'iOS',
    ];

    /**
     * @return array{device: string, browser: string}
     */
    public function describe(?string $userAgent, ?string $appDevice = null, ?string $appPlatform = null): array
    {
        // The mobile app sends its own device name; "Native Mobile App" marks a session as mobile elsewhere.
        if (is_string($appDevice) && trim($appDevice) !== '') {
            $platform = $this->platformName($appPlatform);

            return [
                'device' => trim($appDevice).($platform ? " ({$platform})" : ''),
                'browser' => 'Native Mobile App',
            ];
        }

        $agent = new Agent;
        $agent->setUserAgent($userAgent);

        $platform = $this->platformName($agent->platform() ?: null);

        if ($agent->isPhone() || $agent->isTablet()) {
            $brand = $agent->device();
            $device = ($brand && $brand !== 'WebKit') ? $brand.($platform ? " ({$platform})" : '') : $platform;
        } else {
            $device = $platform;
        }

        return [
            'device' => $device ?: 'Unknown Device',
            'browser' => $agent->browser() ?: 'Unknown Browser',
        ];
    }

    /** "City, Country" for the IP, or "Unknown" when the lookup finds nothing or fails. */
    public function locate(?string $ip): string
    {
        if (! $ip) {
            return 'Unknown';
        }

        try {
            $position = Location::get($ip);
        } catch (Throwable) {
            return 'Unknown';
        }

        if (! $position) {
            return 'Unknown';
        }

        $parts = array_filter([$position->cityName, $position->countryName], fn ($part) => is_string($part) && trim($part) !== '');

        return $parts ? implode(', ', $parts) : 'Unknown';
    }

    private function platformName(?string $platform): ?string
    {
        if (! is_string($platform) || trim($platform) === '') {
            return null;
        }

        return self::PLATFORM_NAMES[strtolower(trim($platform))] ?? trim($platform);
    }
}
