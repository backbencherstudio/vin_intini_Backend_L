<?php

namespace Tests\Unit;

use App\Services\Auth\LoginDeviceDescriber;
use Tests\TestCase;

class LoginDeviceDescriberTest extends TestCase
{
    public function test_app_device_keeps_its_name_and_platform_whatever_the_casing(): void
    {
        $describer = new LoginDeviceDescriber;

        $this->assertSame(
            ['device' => 'Xiaomi 23021RAAEG (Android)', 'browser' => 'Native Mobile App'],
            $describer->describe('Dart/3.5 (dart:io)', 'Xiaomi 23021RAAEG', 'android'),
        );
        $this->assertSame('iPhone (iOS)', $describer->describe(null, 'iPhone', 'iOS')['device']);
        $this->assertSame('Pixel 9a', $describer->describe(null, 'Pixel 9a', null)['device']);
    }

    public function test_browser_logins_use_familiar_platform_names(): void
    {
        $describer = new LoginDeviceDescriber;

        $mac = $describer->describe('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36');
        $this->assertSame(['device' => 'macOS', 'browser' => 'Chrome'], $mac);

        $android = $describer->describe('Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36');
        $this->assertSame(['device' => 'Android', 'browser' => 'Chrome'], $android);

        $iphone = $describer->describe('Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1');
        $this->assertSame(['device' => 'iPhone (iOS)', 'browser' => 'Safari'], $iphone);
    }

    public function test_requests_without_a_browser_are_marked_unknown(): void
    {
        $this->assertSame(
            ['device' => 'Unknown Device', 'browser' => 'Unknown Browser'],
            (new LoginDeviceDescriber)->describe('curl/8.9.1'),
        );
    }

    public function test_missing_ip_gives_unknown_location(): void
    {
        $this->assertSame('Unknown', (new LoginDeviceDescriber)->locate(null));
    }
}
