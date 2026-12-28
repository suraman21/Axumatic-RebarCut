<?php

declare(strict_types=1);

namespace App\Process;

use App\Support\Config;

/**
 * The only place in the application that starts Python.
 *
 * Design rules (docs/SYSTEM-DESIGN.md §6):
 *  - argv array form only, never a shell string;
 *  - absolute interpreter path from config;
 *  - explicit working directory = project root, so `-m optimizer.cli` resolves;
 *  - hard wall-clock deadline, then terminate, then close;
 *  - stdout/stderr read non-blocking so a large child cannot deadlock us.
 *
 * Everything except the actual spawn is a pure function and unit-tested; the
 * spawn itself needs proc_open, which the agent sandbox lacks.
 */
final class PythonRunner implements ProcessRunner
{
    public function __construct(
        private readonly string $bin,
        private readonly string $projectRoot,
        private readonly float $defaultTimeoutS = 15.0,
        private readonly int $maxOutputBytes = 2_000_000,
    ) {
    }

    public static function fromConfig(Config $config): self
    {
        return new self(
            $config->getString('python.bin', ''),
            $config->getString('python.project_root', dirname(__DIR__, 2)),
            (float) $config->getInt('python.health_timeout_s', 15),
        );
    }

    public function bin(): string
    {
        return $this->bin;
    }

    /**
     * Build the command line. Kept separate (and public) so it can be asserted
     * without spawning anything — a mis-built argument list is the most common
     * cause of "works in the terminal, fails from PHP".
     *
     * @param list<string> $arguments
     * @return list<string>
     */
    public function argv(array $arguments): array
    {
        if (trim($this->bin) === '') {
            throw new ProcessException(
                'The Python interpreter is not configured. Set PYTHON_BIN in .env '
                . '(scripts\setup.ps1 writes it for you).'
            );
        }
        return array_merge([$this->bin], array_values($arguments));
    }

    /**
     * Append to a captured stream without letting a chatty child fill memory.
     *
     * @return array{0: string, 1: bool} buffer and whether it was capped
     */
    private static function keep(string $buffer, string $chunk, int $maxBytes, bool $alreadyCapped): array
    {
        if ($alreadyCapped) {
            return [$buffer, true];
        }
        $room = $maxBytes - strlen($buffer);
        if ($room <= 0) {
            return [$buffer, true];
        }
        if (strlen($chunk) <= $room) {
            return [$buffer . $chunk, false];
        }
        return [substr($buffer . $chunk, 0, $maxBytes), true];
    }

    /**
     * Absolute path to a script inside the project, using the platform
     * separator. Windows accepts forward slashes, but a single missed separator
     * is a confusing failure, so build it explicitly.
     *
     * @param list<string> $segments
     */
    public function scriptPath(array $segments): string
    {
        $root = rtrim($this->projectRoot, "/\\");
        return $root . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
    }

    /**
     * @param list<string> $arguments
     */
    public function run(array $arguments, ?float $timeoutS = null): ProcessResult
    {
        if (!function_exists('proc_open')) {
            throw new ProcessException(
                'proc_open is disabled in this PHP build. The optimiser cannot start. '
                . 'Remove proc_open from disable_functions in php.ini.'
            );
        }

        $argv = $this->argv($arguments);
        $timeout = $timeoutS ?? $this->defaultTimeoutS;
        $startedAt = microtime(true);
        $deadline = $startedAt + $timeout;

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        // cwd = project root so `-m optimizer.cli` and relative imports work.
        // Environment is inherited on purpose: a partial env loses SystemRoot on
        // Windows and PATH entries the interpreter needs.
        $process = @proc_open($argv, $descriptors, $pipes, $this->projectRoot ?: null, null);

        if (!is_resource($process)) {
            throw new ProcessException(sprintf(
                'Failed to start the Python interpreter at "%s". Check PYTHON_BIN in .env.',
                $this->bin
            ));
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $stdoutTruncated = false;
        $stderrTruncated = false;
        $timedOut = false;
        $exitCode = -1;
        $pipesOpen = [1 => $pipes[1], 2 => $pipes[2]];

        while (true) {
            $status = proc_get_status($process);

            $open = array_filter($pipesOpen, 'is_resource');
            if ($open === []) {
                // Both pipes are closed; just wait for the child to finish.
                usleep(20_000);
            } else {
                $read = array_values($open);
                $write = null;
                $except = null;
                @stream_select($read, $write, $except, 0, 100_000);

                // Read unconditionally: a child blocked on a full pipe never
                // exits, so we must always drain even after hitting the cap.
                foreach ([1, 2] as $fd) {
                    if (!is_resource($pipesOpen[$fd])) {
                        continue;
                    }
                    $chunk = stream_get_contents($pipesOpen[$fd]);
                    if (!is_string($chunk) || $chunk === '') {
                        if (feof($pipesOpen[$fd])) {
                            fclose($pipesOpen[$fd]);
                            $pipesOpen[$fd] = null;
                        }
                        continue;
                    }
                    if ($fd === 1) {
                        [$stdout, $stdoutTruncated] = self::keep($stdout, $chunk, $this->maxOutputBytes, $stdoutTruncated);
                    } else {
                        [$stderr, $stderrTruncated] = self::keep($stderr, $chunk, $this->maxOutputBytes, $stderrTruncated);
                    }
                }
            }

            if (!$status['running']) {
                $exitCode = (int) $status['exitcode'];
                break;
            }

            if (microtime(true) >= $deadline) {
                $timedOut = true;
                @proc_terminate($process, 9);
                // Give the OS a moment to reap it, then read the final status.
                usleep(100_000);
                $status = proc_get_status($process);
                $exitCode = $status['running'] ? -1 : (int) $status['exitcode'];
                break;
            }
        }

        foreach ([1, 2] as $fd) {
            if (is_resource($pipesOpen[$fd])) {
                $rest = stream_get_contents($pipesOpen[$fd]);
                if (is_string($rest) && $rest !== '') {
                    if ($fd === 1) {
                        [$stdout, $stdoutTruncated] = self::keep($stdout, $rest, $this->maxOutputBytes, $stdoutTruncated);
                    } else {
                        [$stderr, $stderrTruncated] = self::keep($stderr, $rest, $this->maxOutputBytes, $stderrTruncated);
                    }
                }
                fclose($pipesOpen[$fd]);
            }
        }
        @proc_close($process);

        return new ProcessResult(
            exitCode: $exitCode,
            stdout: $stdout,
            stderr: $stderr,
            timedOut: $timedOut,
            durationMs: (microtime(true) - $startedAt) * 1000,
            stdoutTruncated: $stdoutTruncated,
            stderrTruncated: $stderrTruncated,
        );
    }
}
