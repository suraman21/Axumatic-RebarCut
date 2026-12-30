<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * The backend's identity for one signed-in person.
 *
 * `id` is RebarCut's permanent UUID. `externalId` is deliberately kept out of
 * toArray(): it is an integration reference, never a project/ownership key.
 */
final class AuthenticatedUser
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $email,
        public readonly string $role,
        public readonly string $provider,
        public readonly ?string $externalId = null,
        public readonly ?string $createdAt = null,
    ) {
    }

    public function idBytes(): string
    {
        return Uuid::toBytes($this->id);
    }

    /** @return array{id:string,email:?string,role:string,provider:string,created_at:?string} */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'role' => $this->role,
            'provider' => $this->provider,
            'created_at' => $this->createdAt,
        ];
    }
}
