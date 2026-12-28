<?php

declare(strict_types=1);

namespace App\Process;

/**
 * The only capability the rest of the application needs from the engine:
 * "run this argv, give me the result". Depending on this interface instead of
 * the concrete PythonRunner is what lets the whole import→job→solve→validate
 * chain be tested with recorded engine output, on a machine with no Python.
 */
interface ProcessRunner
{
    /**
     * @param list<string> $arguments arguments after the interpreter itself
     */
    public function run(array $arguments, ?float $timeoutS = null): ProcessResult;
}
