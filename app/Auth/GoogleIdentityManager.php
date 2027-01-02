<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Contracts\User as SocialiteUser;

/** Google identity persistence with explicit, non-email-only linking. */
final class GoogleIdentityManager
{
    private const PROVIDER = 'google';

    /** Validate all provider claims before any identity lookup or account write. */
    public function validate(SocialiteUser $google): void
    {
        $this->assertVerified($google);
        $this->email($google);
        $this->externalId($google);
    }

    public function findLinkedUser(string $externalId): ?User
    {
        $identity = $this->identity($externalId);
        if ($identity === null) {
            return null;
        }

        return User::query()->where('id', $identity->user_id)->first();
    }

    /**
     * Create a new account only for a verified Google email that is unused.
     * An existing email is never used to attach this identity to that account.
     */
    public function createAccount(SocialiteUser $google): User
    {
        $this->assertVerified($google);
        $email = $this->email($google);
        $externalId = $this->externalId($google);

        return DB::transaction(function () use ($google, $email, $externalId): User {
            if (User::query()->where('email', $email)->exists()) {
                throw new GoogleAccountException(
                    'This email already belongs to an account. Sign in and explicitly link Google instead.',
                );
            }

            [$firstName, $lastName] = $this->profileNames($google);
            $user = User::create([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
                'password' => null,
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();
            $this->insertIdentity($user, $externalId);

            return $user->fresh() ?: $user;
        });
    }

    /** Link only from an authenticated, verified account with the same email. */
    public function link(User $user, SocialiteUser $google): User
    {
        $this->assertVerified($google);
        $email = $this->email($google);
        $externalId = $this->externalId($google);
        if (!$user->hasVerifiedEmail() || !is_string($user->getAttribute('email'))
            || !hash_equals(strtolower($user->getAttribute('email')), $email)) {
            throw new GoogleAccountException(
                'Verify the account email and use the same verified Google email to link identities.',
            );
        }

        $existing = $this->identity($externalId);
        if ($existing !== null) {
            if (hash_equals((string) $existing->user_id, $this->userBytes($user))) {
                return $user;
            }
            throw new GoogleAccountException('This Google identity is already linked to another account.');
        }
        if ($this->identityForUser($user) !== null) {
            throw new GoogleAccountException('This account already has a linked Google identity.');
        }

        return DB::transaction(function () use ($user, $externalId): User {
            // Re-check inside the transaction so a concurrent link cannot
            // silently move an identity to a different internal user.
            $existing = $this->identity($externalId);
            if ($existing !== null) {
                if (!hash_equals((string) $existing->user_id, $this->userBytes($user))) {
                    throw new GoogleAccountException('This Google identity is already linked to another account.');
                }
                return $user;
            }
            $this->insertIdentity($user, $externalId);

            return $user;
        });
    }

    /** @return array{0:?string,1:?string} */
    private function profileNames(SocialiteUser $google): array
    {
        $raw = method_exists($google, 'getRaw') ? $google->getRaw() : [];
        $first = $raw['given_name'] ?? null;
        $last = $raw['family_name'] ?? null;
        if ((!is_string($first) || trim($first) === '') && is_string($google->getName())) {
            $parts = preg_split('/\s+/', trim($google->getName()), 2) ?: [];
            $first = $parts[0] ?? null;
            $last ??= $parts[1] ?? null;
        }

        return [
            is_string($first) && trim($first) !== '' ? mb_substr(trim($first), 0, 100) : null,
            is_string($last) && trim($last) !== '' ? mb_substr(trim($last), 0, 100) : null,
        ];
    }

    private function assertVerified(SocialiteUser $google): void
    {
        $raw = method_exists($google, 'getRaw') ? $google->getRaw() : [];
        // Google's OIDC claim is boolean true. Do not trust a browser-supplied
        // mapped property or treat the string "false" as verified.
        if (($raw['email_verified'] ?? null) !== true) {
            throw new GoogleAccountException('Google did not verify this email address.');
        }
    }

    private function email(SocialiteUser $google): string
    {
        $email = $google->getEmail();
        if (!is_string($email)) {
            throw new GoogleAccountException('Google did not provide an email address.');
        }
        $email = strtolower(trim($email));
        if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new GoogleAccountException('Google provided an invalid email address.');
        }

        return $email;
    }

    private function externalId(SocialiteUser $google): string
    {
        $id = $google->getId();
        if (!is_string($id) || trim($id) === '' || strlen($id) > 191) {
            throw new GoogleAccountException('Google provided an invalid identity.');
        }

        return $id;
    }

    private function identity(string $externalId): ?object
    {
        return DB::table('auth_identities')
            ->where('provider', self::PROVIDER)
            ->where('external_id', $externalId)
            ->first();
    }

    private function identityForUser(User $user): ?object
    {
        return DB::table('auth_identities')
            ->where('provider', self::PROVIDER)
            ->where('user_id', $this->userBytes($user))
            ->first();
    }

    private function insertIdentity(User $user, string $externalId): void
    {
        DB::table('auth_identities')->insert([
            'id' => Uuid::toBytes(Uuid::v4()),
            'user_id' => $this->userBytes($user),
            'provider' => self::PROVIDER,
            'external_id' => $externalId,
            'created_at' => now(),
        ]);
    }

    private function userBytes(User $user): string
    {
        $id = $user->getAuthIdentifier();
        if (!is_string($id)) {
            throw new GoogleAccountException('The account has no internal identifier.');
        }

        return Uuid::toBytes($id);
    }
}
