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

    'allowed_origins' => array_values(array_unique(array_merge([
        'https://mindunite.com',
        'https://www.mindunite.com',
        'https://mindunite.softvenceomegaforce.cloud',
        'https://vini.softvenceomegaforce.cloud',
        'http://localhost:3000',
        'http://127.0.0.1:3000',
    ], $dynamicOrigins))),

    'allowed_origins_patterns' => [
        '#^https?://.*\.softvenceomegaforce\.cloud$#',
    ],

    'allowed_headers' => ['*'],

    'exposed_headers' => ['Content-Disposition', 'X-Export-Total', 'X-Export-Limit'],

    'max_age' => 86400,

    'supports_credentials' => true,
];
