<?php

declare(strict_types=1);

return [
    // Passport's authorization controller uses the React web session for the
    // consent step; Flutter receives the resulting code through PKCE.
    'guard' => env('PASSPORT_GUARD', 'web'),
    'middleware' => [],

    // Leave these empty to use Passport's protected storage key files.
    'private_key' => env('PASSPORT_PRIVATE_KEY'),
    'public_key' => env('PASSPORT_PUBLIC_KEY'),

    // Null uses the application's default MariaDB connection.
    'connection' => env('PASSPORT_CONNECTION'),
];
