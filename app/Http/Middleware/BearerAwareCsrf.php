<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;

/**
 * Use Laravel 12's CSRF middleware while allowing machine-to-machine Bearer
 * calls on the project routes. Authentication still runs for every request: an
 * invalid Bearer header never falls back to a browser session.
 */
final class BearerAwareCsrf extends ValidateCsrfToken
{
    public function handle($request, Closure $next)
    {
        if (is_object($request) && method_exists($request, 'bearerToken') && $request->bearerToken()) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }
}
