<?php

declare(strict_types=1);

namespace App\Process;

use RuntimeException;

/**
 * The engine could not be started, or could not be trusted once it ran.
 *
 * It carries a catalogue code rather than a bare message, because "Python is
 * not configured" and "the disk is full" both used to arrive at the browser as
 * E4001: every uncaught RuntimeException was reported as a storage failure.
 * E3005 is the catalogue's answer for "the optimisation engine is not
 * available", which is what a missing interpreter, a disabled `proc_open` or a
 * failed spawn all mean to the person reading the screen.
 */
final class ProcessException extends RuntimeException
{
    public function __construct(
        string $detail = '',
        public readonly string $errorCode = 'E3005',
    ) {
        parent::__construct($detail);
    }
}
