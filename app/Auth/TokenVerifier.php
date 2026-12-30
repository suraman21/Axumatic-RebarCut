<?php

declare(strict_types=1);

namespace App\Auth;

/** Provider-neutral contract for verifying a caller's bearer token. */
interface TokenVerifier
{
    /** @return array<string,mixed> verified claims; `sub` is the external identity. */
    public function verify(string $token): array;
}
