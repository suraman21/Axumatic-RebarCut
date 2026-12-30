<?php

declare(strict_types=1);

namespace App\Auth;

use PDO;
use Throwable;

/** MariaDB identity mapping; external IDs never become foreign keys. */
final class PdoUserRepository implements UserRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function findOrCreate(string $provider, string $externalId, array $claims): AuthenticatedUser
    {
        $provider = strtolower(trim($provider));
        // External subjects are opaque, exact bytes. Do not trim or case-fold
        // them: VARBINARY storage and lookup must preserve that distinction.
        if (
            $provider === ''
            || strlen($provider) > 32
            || preg_match('/^[a-z0-9_-]+$/', $provider) !== 1
            || trim($externalId) === ''
            || strlen($externalId) > 191
        ) {
            throw new AuthException('E1101', 'The external identity is invalid.');
        }

        $existing = $this->findIdentity($provider, $externalId);
        if ($existing !== null) {
            return $this->userFromRow($existing, $provider, $externalId);
        }

        $email = self::profileEmail($claims['email'] ?? null);
        $userId = Uuid::v4();
        $identityId = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');

        try {
            $this->pdo->beginTransaction();
            // Re-check inside the transaction so two first requests cannot
            // create two internal users for the same external identity.
            $existing = $this->findIdentity($provider, $externalId);
            if ($existing !== null) {
                $this->pdo->commit();
                return $this->userFromRow($existing, $provider, $externalId);
            }

            $insertUser = $this->pdo->prepare(
                'INSERT INTO users (id, email, password_hash, role, created_at, updated_at)
                 VALUES (?, ?, NULL, \'member\', ?, ?)'
            );
            $insertUser->execute([Uuid::toBytes($userId), $email, $now, $now]);

            $insertIdentity = $this->pdo->prepare(
                'INSERT INTO auth_identities (id, user_id, provider, external_id, created_at)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $insertIdentity->execute([
                Uuid::toBytes($identityId),
                Uuid::toBytes($userId),
                $provider,
                $externalId,
                $now,
            ]);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($error instanceof AuthException) {
                throw $error;
            }

            // A concurrent request may have won the identity insert. Resolve
            // that row instead of creating a second RebarCut user.
            $existing = $this->findIdentity($provider, $externalId);
            if ($existing !== null) {
                return $this->userFromRow($existing, $provider, $externalId);
            }
            if ($this->isDuplicate($error)) {
                // Do not link an existing password account merely because its
                // email matches a Clerk profile. Automatic linking is disabled.
                throw new AuthException('E1104', 'This email belongs to another RebarCut account; automatic linking is disabled.');
            }
            throw $error;
        }

        return new AuthenticatedUser($userId, $email, 'member', $provider, $externalId, $now);
    }

    /** @return array<string,mixed>|null */
    private function findIdentity(string $provider, string $externalId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT u.id, u.email, u.role, u.created_at, a.provider, a.external_id
             FROM auth_identities a
             INNER JOIN users u ON u.id = a.user_id
             WHERE a.provider = ? AND a.external_id = ?
             LIMIT 1'
        );
        $statement->execute([$provider, $externalId]);
        $row = $statement->fetch();
        return is_array($row) ? $row : null;
    }

    /** @param array<string,mixed> $row */
    private function userFromRow(array $row, string $provider, string $externalId): AuthenticatedUser
    {
        $id = is_string($row['id'] ?? null) ? $row['id'] : '';
        $email = isset($row['email']) && is_string($row['email']) ? $row['email'] : null;
        $role = isset($row['role']) && is_string($row['role']) ? $row['role'] : 'member';
        $createdAt = isset($row['created_at']) && is_string($row['created_at']) ? $row['created_at'] : null;
        return new AuthenticatedUser(Uuid::fromBytes($id), $email, $role, $provider, $externalId, $createdAt);
    }

    private static function profileEmail(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $email = strtolower(trim($value));
        if ($email === '' || strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        return $email;
    }

    private function isDuplicate(Throwable $error): bool
    {
        $message = $error->getMessage();
        return str_contains($message, '23000') || str_contains(strtolower($message), 'duplicate entry');
    }
}
