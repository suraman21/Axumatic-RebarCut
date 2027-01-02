<?php

declare(strict_types=1);

return [
    // React is same-origin and Android is a native client; neither needs a
    // cross-origin browser grant. Keep the policy explicit so a future config
    // change cannot silently turn on credentialed CORS.
    'paths' => ['api/*', 'oauth/*', 'auth/*'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => [],
    'allowed_origins_patterns' => [],
    'allowed_headers' => [
        'Content-Type',
        'Authorization',
        'X-CSRF-TOKEN',
        'X-XSRF-TOKEN',
    ],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
];
