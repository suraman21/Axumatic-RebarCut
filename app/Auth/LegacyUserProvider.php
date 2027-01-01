<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use InvalidArgumentException;

/**
 * Eloquent user provider for the legacy binary-UUID schema.
 *
 * Authentication identifiers are canonical UUID strings outside the database
 * and BINARY(16) values inside it. Credential queries are deliberately limited
 * to email and id; roles and ownership data are never accepted from a client.
 */
final class LegacyUserProvider extends EloquentUserProvider
{
    public function retrieveById($identifier)
    {
        $bytes = $this->identifierToBytes($identifier);

        return $bytes === null ? null : parent::retrieveById($bytes);
    }

    /** Remember-me is disabled because the legacy table has no token column. */
    public function retrieveByToken($identifier, #[\SensitiveParameter] $token)
    {
        return null;
    }

    /** Remember-me writes are deliberately no-ops for the same reason. */
    public function updateRememberToken(UserContract $user, #[\SensitiveParameter] $token)
    {
        // No database write and no token creation.
    }

    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials)
    {
        $allowed = [];

        if (array_key_exists('email', $credentials)) {
            if (!is_string($credentials['email'])) {
                return null;
            }
            $email = strtolower(trim($credentials['email']));
            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return null;
            }
            $allowed['email'] = $email;
        }

        if (array_key_exists('id', $credentials)) {
            $bytes = $this->identifierToBytes($credentials['id']);
            if ($bytes === null) {
                return null;
            }
            $allowed['id'] = $bytes;
        }

        return parent::retrieveByCredentials($allowed);
    }

    private function identifierToBytes(mixed $identifier): ?string
    {
        if (!is_string($identifier) || $identifier === '') {
            return null;
        }
        // Binary identifiers are already in the database representation. Do
        // not trim them: arbitrary bytes may be legitimate UUID octets.
        if (strlen($identifier) === 16) {
            return $identifier;
        }

        try {
            return Uuid::toBytes($identifier);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
