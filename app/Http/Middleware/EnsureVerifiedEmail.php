<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Allow the OAuth controller to handle guests, but never issue a browser
 * authorization or token-management response for an unverified account.
 */
final class EnsureVerifiedEmail
{
    public function handle(Request $request, Closure $next): Response
    {
        // Bearer requests belong to Passport or the explicitly retained legacy
        // Clerk compatibility path. Do not inspect or invalidate an unrelated
        // browser session while handling them. Passport's guard may have cleared
        // the header after rejecting a token, so use the middleware marker too.
        if ($request->bearerToken() || $request->attributes->get('project_bearer_present')) {
            return $next($request);
        }

        $user = Auth::guard('web')->user();
        if ($user === null) {
            return $next($request);
        }
        if ($user instanceof User && $user->hasVerifiedEmail()) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json([
                'error' => [
                    'code' => 'E1101',
                    'message' => 'Verify your email address before continuing.',
                ],
            ], 401);
        }

        return redirect('/app');
    }
}
