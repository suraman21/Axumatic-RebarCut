<?php

declare(strict_types=1);

namespace App\Auth;

use RuntimeException;

/** A safe, catalogued authentication or authorization failure. */
final class AuthException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly string $detail = '',
    ) {
        parent::__construct($detail !== '' ? $detail : $errorCode);
    }
}
