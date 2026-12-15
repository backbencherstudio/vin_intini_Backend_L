<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * `throttle:X,Y` with its own counter per route.
 *
 * Laravel keys a plain `throttle:X,Y` by user or IP only, so every such route
 * shares one counter: two `recovery-init` calls and one wrong recovery email
 * used up the three tries of `recovery-send-otp`. Named limiters are unchanged.
 */
class ThrottleRequestsPerRoute extends ThrottleRequests
{
    /**
     * @param  Request  $request
     */
    protected function resolveRequestSignature($request): string
    {
        $route = $request->route();
        $routeKey = $route ? implode('|', $route->methods()).' '.$route->uri() : '';

        return sha1(parent::resolveRequestSignature($request).'|'.$routeKey);
    }
}
