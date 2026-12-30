<?php

declare(strict_types=1);

namespace App\Auth;

/** Maps an external identity to RebarCut's permanent internal user UUID. */
interface UserRepository
{
    /** @param array<string,mixed> $claims verified provider claims, never browser-supplied profile data */
    public function findOrCreate(string $provider, string $externalId, array $claims): AuthenticatedUser;
}
