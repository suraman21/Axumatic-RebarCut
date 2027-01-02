<?php

declare(strict_types=1);

namespace App\Providers;

use App\Auth\ClerkJwtVerifier;
use App\Auth\LegacyUserProvider;
use App\Auth\TokenVerifier;
use App\Passport\AuthCode;
use App\Passport\Client;
use App\Passport\DeviceCode;
use App\Passport\Token;
use DateInterval;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Fortify;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TokenVerifier::class, static function (): TokenVerifier {
            $issuer = (string) config('auth.legacy.clerk_issuer', '');
            $jwksUrl = (string) config('auth.legacy.clerk_jwks_url', '');
            $audience = (string) config('auth.legacy.clerk_audience', '');

            return new ClerkJwtVerifier(
                $issuer,
                $jwksUrl,
                $audience === '' ? null : $audience,
                null,
                (int) config('auth.legacy.clock_skew_s', 60),
            );
        });

        // Fortify's default link-based routes stay disabled; the application
        // exposes only its explicit /auth OTP route set.
        Fortify::ignoreRoutes();

        // Passport's package route file is suppressed. P7-08 registers only
        // the reviewed authorization-code/PKCE, refresh and owner-scoped
        // token-management routes in routes/web.php and routes/api.php.
        Passport::ignoreRoutes();
        Passport::$registersJsonApiRoutes = false;
        Passport::authorizationView('oauth.authorize');
        Passport::defaultScopes('workspace');
        Passport::tokensCan([
            'workspace' => 'Access your own schedules, uploads and cutting plans',
            'tokens:manage' => 'List and revoke your own OAuth tokens',
        ]);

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
