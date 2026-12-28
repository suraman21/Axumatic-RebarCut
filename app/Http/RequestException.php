<?php

declare(strict_types=1);

namespace App\Http;

use RuntimeException;

/** A malformed request: carries the catalogue code the browser will see. */
final class RequestException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly string $detail = '',
    ) {
        parent::__construct($detail !== '' ? $detail : $errorCode);
    }
}
