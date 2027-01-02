<?php

declare(strict_types=1);

namespace App\Auth;

use RuntimeException;

/** A safe, user-facing Google identity policy failure. */
final class GoogleAccountException extends RuntimeException
{
}
