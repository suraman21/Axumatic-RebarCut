<?php

/**
 * Laravel 13 application front controller. public/index.php dispatches here;
 * legacy/index.php remains only for an explicit operator rollback.
 */

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use App\Http\Middleware\BearerAwareCsrf;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Passport\Http\Middleware\CheckToken;
use Laravel\Passport\Http\Middleware\CheckTokenForAnyScope;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
        // OAuth token routes live at /oauth; application API routes below are
        // declared with their full /api prefix so the legacy contract is clear.
        apiPrefix: '',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Laravel's web group supplies the session and CSRF middleware used by Fortify.
        // Any legacy auth middleware fallback returns to the anonymous workspace,
        // never to a sign-in screen. Current project routes resolve guests themselves.
        $middleware->redirectGuestsTo('/app');
        $middleware->redirectUsersTo('/app');
        $middleware->alias([
            'scope' => CheckToken::class,
            'scope.any' => CheckTokenForAnyScope::class,
        ]);

        // The project route layer supports anonymous browser sessions, guest
        // mobile capabilities, and legacy account Bearer tokens. Keep the normal
        // web session middleware, but use Bearer-aware CSRF only in this group;
        // Fortify's legacy /auth routes retain Laravel's standard web group.
        $middleware->group('project', [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            BearerAwareCsrf::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api', 'api/*') || $request->expectsJson(),
        );
    })->create();
