<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

final class HttpSecurityTest extends TestCase
{
    public function test_browser_account_post_is_csrf_protected(): void
    {
        // Laravel skips CSRF automatically while running unit tests. Switch
        // this request to production mode so the real middleware is exercised.
        $this->app['env'] = 'production';
        $this->postJson('/auth/register', [
            'first_name' => 'No',
            'email' => 'csrf@example.com',
            'password' => 'a-secure-password',
            'password_confirmation' => 'a-secure-password',
        ])->assertStatus(419);
    }

    public function test_only_custom_auth_routes_are_exposed(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())->map(static fn ($route) => $route->uri())->all();
        foreach (['auth/login', 'auth/register', 'auth/verify-email', 'auth/password/reset', 'auth/google/callback'] as $uri) {
            $this->assertContains($uri, $uris);
        }
        foreach (['login', 'register', 'forgot-password', 'reset-password/{token}', 'email/verify/{id}/{hash}', 'two-factor-challenge', 'passkeys/login/options'] as $uri) {
            $this->assertNotContains($uri, $uris);
        }
        $this->assertContains('sign-in/{section?}', $uris);
        $this->assertContains('sign-up/{section?}', $uris);
        $this->assertContains('account/{section?}', $uris);
        foreach (['api', 'api/error-catalog', 'api/auth/me', 'api/uploads', 'api/optimisations'] as $uri) {
            $this->assertContains($uri, $uris);
        }

        $this->getJson('/api')->assertOk()->assertJsonPath('status', 'ok');
        $this->getJson('/api/error-catalog')
            ->assertOk()
            ->assertJsonStructure(['data' => ['E1100', 'E1101']]);
    }

    public function test_login_rate_limit_is_enforced(): void
    {
        $credentials = ['email' => 'rate-login@example.com', 'password' => 'wrong-password'];
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/auth/login', $credentials)->assertUnprocessable();
        }

        $this->postJson('/auth/login', $credentials)->assertStatus(429);
    }

    public function test_otp_rate_limit_is_enforced_without_account_enumeration(): void
    {
        $credentials = ['email' => 'unknown-rate@example.com'];
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->postJson('/auth/verify-email/resend', $credentials)->assertOk();
        }

        $this->postJson('/auth/verify-email/resend', $credentials)->assertStatus(429);
    }

    public function test_only_legacy_bearer_migration_exempts_csrf(): void
    {
        // The HTTP kernel syncs the web middleware group into the router.
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $router = $this->app->make('router');
        $login = Route::getRoutes()->getByName('auth.login.store');
        $migration = Route::getRoutes()->getByName('auth.migrate-email');
        $this->assertContains(PreventRequestForgery::class, $router->gatherRouteMiddleware($login));
        $this->assertNotContains(PreventRequestForgery::class, $router->gatherRouteMiddleware($migration));
    }
}
