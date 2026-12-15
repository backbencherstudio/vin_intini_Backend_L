<?php

declare(strict_types=1);

$dynamicOrigins = [];

$frontendUrl = env('FRONTEND_URL');
if (is_string($frontendUrl) && trim($frontendUrl) !== '') {
    $parsed = parse_url(trim($frontendUrl));
    if (! empty($parsed['scheme']) && ! empty($parsed['host'])) {
        $origin = $parsed['scheme'].'://'.$parsed['host'];
        if (! empty($parsed['port'])) {
            $origin .= ':'.$parsed['port'];
        }
        $dynamicOrigins[] = $origin;
    }
}

$extraCorsOrigins = env('CORS_ALLOWED_ORIGINS');
if (is_string($extraCorsOrigins) && trim($extraCorsOrigins) !== '') {
    foreach (explode(',', $extraCorsOrigins) as $item) {
        $trimmed = rtrim(trim($item), '/');
        if ($trimmed !== '') {
            $dynamicOrigins[] = $trimmed;
        }
    }
}

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    // Production accepts only the origins configured through FRONTEND_URL / CORS_ALLOWED_ORIGINS.
    // Localhost is allowed only for local development and tests; no wildcard patterns, because
    // credentials are supported and any matching subdomain could make authenticated requests.
    'allowed_origins' => array_values(array_unique(array_merge(
        in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)
            ? ['http://localhost:3000', 'http://127.0.0.1:3000']
            : [],
        $dynamicOrigins,
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['Content-Disposition', 'X-Export-Total', 'X-Export-Limit'],

    'max_age' => 86400,

    'supports_credentials' => true,
];
