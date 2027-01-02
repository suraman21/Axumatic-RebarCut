<?php

declare(strict_types=1);

use App\Models\User;

$clerkDomain = trim((string) env('CLERK_DOMAIN', ''));
$clerkIssuer = rtrim((string) env('CLERK_ISSUER', $clerkDomain !== '' ? 'https://'.$clerkDomain : ''), '/');

return [
    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
    ],

    'guards' => [
        // React uses Laravel's session guard and CSRF middleware.
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
        // Flutter uses Passport-issued Bearer tokens through Passport's guard.
        'api' => [
            'driver' => 'passport',
            'provider' => 'users',
        ],
    ],

    'providers' => [
        'users' => [
            'driver' => 'legacy',
            'model' => env('AUTH_MODEL', User::class),
        ],
    ],

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],
    ],

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

    'otp' => [
        'ttl_minutes' => max(1, (int) env('OTP_TTL_MINUTES', 10)),
    ],

    // Existing Flutter clients still present Clerk JWTs. React uses the web
    // session above; this configuration is only for that compatibility path.
    'legacy' => [
        'provider' => env('AUTH_PROVIDER', 'clerk'),
        'clerk_issuer' => $clerkIssuer,
        'clerk_jwks_url' => env('CLERK_JWKS_URL', $clerkIssuer !== '' ? $clerkIssuer.'/.well-known/jwks.json' : ''),
        'clerk_audience' => env('CLERK_AUDIENCE', ''),
        'clock_skew_s' => (int) env('AUTH_CLOCK_SKEW_S', 60),
    ],
];
