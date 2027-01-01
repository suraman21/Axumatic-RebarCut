<?php

declare(strict_types=1);

return [
    'guard' => 'web',
    'middleware' => ['web'],
    'auth_middleware' => 'auth',
    'passwords' => 'users',
    'username' => 'email',
    'email' => 'email',
    'views' => false,
    'home' => '/app',
    'prefix' => '',
    'domain' => null,
    'lowercase_usernames' => true,

    // The existing users table has no name column; email_verified_at is added
    // only by the additive 0005 migration. The approved recovery flow uses OTP
    // rather than Fortify's default email link. Custom actions/routes will enable
    // only the approved features after their schema and tests are ready. In
    // particular, no 2FA or passkeys feature.
    'features' => [
        // Features::registration(),
        // Features::resetPasswords(),
        // Features::emailVerification(),
        // Features::updateProfileInformation(),
        // Features::updatePasswords(),
    ],

    'limiters' => [
        'login' => 'login',
    ],

    'redirects' => [
        'login' => '/app',
        'logout' => '/',
        'register' => '/app',
        'email-verification' => '/app',
        'password-reset' => '/app',
    ],
];
