<?php

declare(strict_types=1);

namespace App\Auth;

use InvalidArgumentException;

/**
 * An opaque, account-free capability for the installed mobile client.
 *
 * The client generates 32 random bytes and stores the resulting token. The
 * server never sees or stores an account for it. A keyed derivation gives the
 * same private workspace owner on every request without putting that owner ID
 * in the token or creating a global/public workspace.
 */
final class GuestToken
{
    public const PREFIX = 'guest_';

    public static function isGuestToken(string $token): bool
    {
        return str_starts_with($token, self::PREFIX);
    }

    public static function ownerId(string $token, string $appKey): string
    {
        if (preg_match('/^guest_[a-f0-9]{64}$/D', $token) !== 1) {
            throw new InvalidArgumentException('The guest workspace token is invalid.');
        }
        if (trim($appKey) === '') {
            throw new InvalidArgumentException('The application key is not configured.');
        }

        $digest = hash_hmac('sha256', $token, $appKey, true);

        return Uuid::fromBytes(substr($digest, 0, 16));
    }
}
