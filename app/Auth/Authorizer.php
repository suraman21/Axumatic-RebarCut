<?php

declare(strict_types=1);

namespace App\Auth;

/** Backend authorization rules. Browser roles and ownership claims are never trusted. */
final class Authorizer
{
    public static function owns(?string $internalUserId, mixed $recordOwnerId): bool
    {
        if ($internalUserId === null || !is_string($recordOwnerId) || trim($recordOwnerId) === '') {
            return false;
        }
        try {
            return hash_equals(Uuid::normalize($internalUserId), Uuid::normalize($recordOwnerId));
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    public function requireOwner(AuthenticatedUser $user, mixed $recordOwnerId): void
    {
        if (!self::owns($user->id, $recordOwnerId)) {
            throw new AuthException('E1103', 'This resource belongs to another RebarCut user.');
        }
    }

    /** Admins may manage accounts; data ownership remains an separate check. */
    public function canManageAccount(AuthenticatedUser $actor, AuthenticatedUser $target): bool
    {
        return $actor->role === 'admin' || self::owns($actor->id, $target->id);
    }
}
