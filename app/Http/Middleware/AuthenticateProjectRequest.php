<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\AuthenticatedUser;
use App\Auth\AuthException;
use App\Auth\Authentication;
use App\Auth\GuestToken;
use App\Auth\PdoUserRepository;
use App\Auth\TokenVerifier;
use App\Auth\Uuid;
use App\Http\ApiResponse;
use App\Http\Request as LegacyRequest;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\Exceptions\MissingScopeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Resolve the private owner for an existing project request.
 *
 * Browser visitors without an account receive an opaque owner in their Laravel
 * session. The installed client can instead present an opaque guest Bearer
 * token. Both paths use the same backend ownership checks as account users;
 * neither makes schedules or plans globally readable.
 *
 * Existing Passport and legacy Clerk Bearer identities remain supported for
 * rollback compatibility. A Bearer header always means Bearer authentication,
 * never a fallback to a browser session.
 */
final class AuthenticateProjectRequest
{
    public const GUEST_SESSION_KEY = 'rebarcut.guest_owner_id';

    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();
        if (is_string($bearer) && $bearer !== '' && GuestToken::isGuestToken($bearer)) {
            $request->attributes->set('project_bearer_present', true);

            if (trim((string) config('app.key', '')) === '') {
                return $this->error('E1102', 'Workspace access is temporarily unavailable.');
            }

            try {
                $ownerId = GuestToken::ownerId($bearer, (string) config('app.key', ''));
            } catch (Throwable) {
                return $this->error('E1101', 'This guest workspace is invalid. Reload the app and try again.');
            }

            $this->setOwner($request, $ownerId, 'guest_mobile');

            return $next($request);
        }

        if (is_string($bearer) && $bearer !== '') {
            // Passport's guard clears a rejected Authorization header. Keep an
            // explicit marker so the later verification middleware cannot
            // mistake this request for a browser session.
            $request->attributes->set('project_bearer_present', true);

            try {
                $user = Auth::guard('api')->user();
            } catch (Throwable) {
                $user = null;
            }

            if ($user instanceof User) {
                try {
                    $token = $user->currentAccessToken();
                    if ($token === null || $token->cant('workspace')) {
                        throw new MissingScopeException('workspace');
                    }
                } catch (MissingScopeException) {
                    return $this->error('E1103', 'The token does not allow workspace access.');
                }

                $request->setUserResolver(static fn (): User => $user);
                $this->setOwner($request, $user->getAuthIdentifier(), 'passport');

                return $next($request);
            }

            if ($user !== null) {
                return $this->error('E1101', 'The workspace session is invalid or has expired.');
            }

            try {
                $user = $this->legacyClerkUser($bearer);
            } catch (AuthException $error) {
                return $this->error($error->errorCode, $error->detail);
            } catch (Throwable) {
                return $this->error('E1102', 'Workspace access is temporarily unavailable.');
            }

            if (!$user instanceof User) {
                return $this->error('E1101', 'The workspace session is invalid or has expired.');
            }

            $request->setUserResolver(static fn (): User => $user);
            $this->setOwner($request, $user->getAuthIdentifier(), 'clerk');

            return $next($request);
        }

        // An existing verified account session can continue to use its old
        // workspace. With no account session, create an anonymous private one
        // instead of redirecting the visitor to a registration screen.
        $user = Auth::guard('web')->user();
        if ($user instanceof User) {
            $request->setUserResolver(static fn (): User => $user);
            $this->setOwner($request, $user->getAuthIdentifier(), 'web');

            return $next($request);
        }

        $origin = $request->headers->get('Origin');
        if (is_string($origin) && trim($origin) !== ''
            && !LegacyRequest::sameOrigin($origin, $request->getHttpHost())) {
            return $this->error('E1100', 'Cross-origin workspace access is not allowed.');
        }

        $ownerId = $this->browserGuestOwner($request);
        if ($ownerId === null) {
            return $this->error('E1102', 'Workspace access is temporarily unavailable.');
        }
        $this->setOwner($request, $ownerId, 'guest_browser');

        return $next($request);
    }

    private function browserGuestOwner(Request $request): ?string
    {
        // The project middleware group starts the session before this runs.
        // Never invent a fresh owner for a request without a session: doing so
        // would make each request a different workspace and could lose or mix
        // private history. Fail closed instead; normal browser requests already
        // have a session and receive the persistent guest owner above.
        if (!$request->hasSession()) {
            return null;
        }

        $session = $request->session();
        $ownerId = $session->get(self::GUEST_SESSION_KEY);
        if (is_string($ownerId) && Uuid::isValid($ownerId)) {
            return Uuid::normalize($ownerId);
        }

        $ownerId = Uuid::v4();
        $session->put(self::GUEST_SESSION_KEY, $ownerId);

        return $ownerId;
    }

    private function setOwner(Request $request, string $ownerId, string $source): void
    {
        $request->attributes->set('project_owner_id', Uuid::normalize($ownerId));
        $request->attributes->set('project_identity_source', $source);
    }

    private function legacyClerkUser(string $bearer): ?User
    {
        $identity = (new Authentication(
            app(TokenVerifier::class),
            // Use Laravel's configured connection, including test and target
            // database settings, rather than opening a second PDO connection.
            static fn (): PdoUserRepository => new PdoUserRepository(
                app('db')->connection()->getPdo(),
            ),
            (string) config('auth.legacy.provider', 'clerk'),
        ))->authenticate('Bearer '.$bearer);

        if (!$identity instanceof AuthenticatedUser) {
            return null;
        }

        return User::query()->whereKey($identity->id)->first();
    }

    private function error(string $code, string $detail = ''): Response
    {
        $result = ApiResponse::refuse($code, $detail);

        return response($result['body'], $result['status'], $result['headers']);
    }
}
