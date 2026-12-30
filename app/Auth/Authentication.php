<?php

declare(strict_types=1);

namespace App\Auth;

use Closure;
use Throwable;

/** Verifies each request and resolves its external identity to an internal user. */
final class Authentication
{
    /**
     * @param UserRepository|Closure():UserRepository $users a repository or a
     *        lazy factory; the factory is not invoked until token verification
     *        and external-identity validation have succeeded.
     */
    public function __construct(
        private readonly TokenVerifier $verifier,
        private readonly UserRepository|Closure $users,
        private readonly string $provider = 'clerk',
    ) {
    }

    public function authenticate(?string $authorization): AuthenticatedUser
    {
        $token = $this->bearerToken($authorization);
        try {
            $claims = $this->verifier->verify($token);
        } catch (AuthException $error) {
            throw $error;
        } catch (Throwable) {
            throw new AuthException('E1101', 'The sign-in session could not be verified.');
        }

        $externalId = $claims['sub'] ?? null;
        if (!is_string($externalId) || trim($externalId) === '' || strlen($externalId) > 191) {
            throw new AuthException('E1101', 'The token has no usable external identity.');
        }

        try {
            // The repository, not the JWT or browser, chooses the internal UUID
            // and the role. A provider can be replaced without changing either.
            // Resolve a lazy factory only after the token is trustworthy; an
            // unauthenticated request should not need a database connection.
            $users = $this->users instanceof Closure ? ($this->users)() : $this->users;
            if (!$users instanceof UserRepository) {
                throw new AuthException('E1102', 'The RebarCut account store is not configured.');
            }
            return $users->findOrCreate($this->provider, $externalId, $claims);
        } catch (AuthException $error) {
            throw $error;
        } catch (Throwable) {
            throw new AuthException('E1102', 'The RebarCut account store is temporarily unavailable.');
        }
    }

    private function bearerToken(?string $authorization): string
    {
        if ($authorization === null || trim($authorization) === '') {
            throw new AuthException('E1100', 'Sign in to continue.');
        }
        if (preg_match('/^Bearer\s+([^\s]+)$/i', trim($authorization), $matches) !== 1) {
            throw new AuthException('E1100', 'Send the sign-in session as a Bearer token.');
        }
        return $matches[1];
    }
}
