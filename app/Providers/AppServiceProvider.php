<?php

declare(strict_types=1);

namespace App\Providers;

use App\Auth\LegacyUserProvider;
use App\Passport\AuthCode;
use App\Passport\Client;
use App\Passport\DeviceCode;
use App\Passport\Token;
use DateInterval;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Fortify;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Do not expose Fortify's scaffold routes/actions until the custom
        // schema-compatible account and OTP flows replace them.
        Fortify::ignoreRoutes();

        // Passport's package routes are opt-in only during P7-08. Until the
        // schema-compatible PKCE endpoints are implemented, do not expose its
        // token, consent, client-management, refresh, or device-code routes.
        Passport::ignoreRoutes();
        Passport::$registersJsonApiRoutes = false;

        // Keep Passport's user and ownership IDs compatible with users.id while
        // its JWT subjects and client primary keys remain canonical strings.
        Passport::useTokenModel(Token::class);
        Passport::useAuthCodeModel(AuthCode::class);
        Passport::useClientModel(Client::class);
        Passport::useDeviceCodeModel(DeviceCode::class);

        // V1 uses authorization code + PKCE for Flutter and Fortify sessions
        // for React. Device-code, password and implicit grants stay disabled;
        // client-credentials policy is reviewed in the P7-08 hardening task.
        Passport::$deviceCodeGrantEnabled = false;
        Passport::$passwordGrantEnabled = false;
        Passport::$implicitGrantEnabled = false;
        Passport::tokensExpireIn(new DateInterval('PT1H'));
        Passport::refreshTokensExpireIn(new DateInterval('P30D'));
        Passport::personalAccessTokensExpireIn(new DateInterval('PT1H'));
    }

    public function boot(): void
    {
        Auth::provider('legacy', static function ($app, array $config): LegacyUserProvider {
            return new LegacyUserProvider($app['hash'], $config['model']);
        });
    }
}
