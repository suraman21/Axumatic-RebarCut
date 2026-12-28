<?php

declare(strict_types=1);

namespace App\Import;

use RuntimeException;

/**
 * A failure that has a user-facing answer.
 *
 * `errorCode` is the key in App\Support\ErrorCatalog, so the message shown to
 * the engineer always comes from the catalogue and never from exception text.
 * `detail` carries the specifics ("row 5: cutting length 14 500 mm does not fit
 * a 12 000 mm bar") that the UI shows underneath the headline — it is safe to
 * show, unlike a stack trace or a child-process stderr.
 */
final class ImportException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly string $detail = '',
    ) {
        parent::__construct($detail !== '' ? $detail : $errorCode);
    }
}
