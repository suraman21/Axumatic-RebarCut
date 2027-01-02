<?php

declare(strict_types=1);

use Laravel\Fortify\Features;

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

    // AppServiceProvider/FortifyServiceProvider suppress Fortify's package
    // routes. These flags retain the historical compatibility pipeline only;
    // custom routes in routes/web.php are not used by current guest clients.
    // OTP is never a second login factor, and 2FA/passkeys are not enabled.
    'features' => [
        Features::registration(),
        Features::resetPasswords(),
        Features::emailVerification(),
    ],

    'limiters' => [
        'login' => 'login',
        'otp' => 'otp',
    ],

    'redirects' => [
        'login' => '/app',
        'logout' => '/app',
        'register' => '/app',
        'email-verification' => '/app',
        'password-reset' => '/app',
    ],
];
