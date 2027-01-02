<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Http\Responses\VerificationRequiredResponse;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Laravel\Fortify\Contracts\RegisterResponse as RegisterResponseContract;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Fortify\Fortify;

final class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // AppServiceProvider suppresses Fortify's package routes. The
        // application owns a small /auth route set with custom OTP actions.
        $this->app->bind(CreatesNewUsers::class, CreateNewUser::class);
        $this->app->bind(ResetsUserPasswords::class, ResetUserPassword::class);
        $this->app->bind(RegisterResponseContract::class, VerificationRequiredResponse::class);
    }

    public function boot(): void
    {
        RateLimiter::for('login', static function (Request $request) {
            return Limit::perMinute(5)->by(
                Str::lower((string) $request->input('email')).'|'.$request->ip(),
            );
        });
        RateLimiter::for('otp', static function (Request $request) {
            return Limit::perMinute(6)->by(
                Str::lower((string) $request->input('email')).'|'.$request->ip(),
            );
        });

        // Retain Fortify's login pipeline and rate limiting, but accept only
        // email/password credentials and a verified email. Remember-me is
        // deliberately forced off for the legacy schema.
        Fortify::authenticateUsing(static function (Request $request) {
            $request->merge(['remember' => false]);
            $guard = Auth::guard(config('fortify.guard', 'web'));
            if (!$guard instanceof StatefulGuard || !method_exists($guard, 'getProvider')) {
                return null;
            }
            $provider = $guard->getProvider();
            $email = Str::lower(trim((string) $request->input('email', '')));
            $password = $request->input('password');
            if ($email === '' || !is_string($password)) {
                return null;
            }
            $user = $provider->retrieveByCredentials(['email' => $email, 'password' => $password]);
            if ($user === null || !$provider->validateCredentials($user, ['password' => $password])) {
                return null;
            }
            if (!method_exists($user, 'hasVerifiedEmail') || !$user->hasVerifiedEmail()) {
                return null;
            }

            return $user;
        });
    }
}
