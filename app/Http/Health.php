<?php

declare(strict_types=1);

namespace App\Http;

use App\Process\ProcessResult;
use App\Support\Config;

/**
 * Builds the /api/health payload.
 *
 * The point of this endpoint is that a broken local setup is readable instead
 * of a blank page: it says which side failed (Python path, database) and what
 * to check. Checks are injectable so the logic is testable without a database
 * or a Python interpreter.
 */
final class Health
{
    /**
     * @param callable():array{ok:bool,detail?:string} $pythonCheck
     * @param callable():array{ok:bool,detail?:string} $databaseCheck
     * @return array<string,mixed>
     */
    public static function snapshot(
        Config $config,
        callable $pythonCheck,
        callable $databaseCheck,
    ): array {
        $engine = self::run($pythonCheck);
        $database = self::run($databaseCheck);

        $ok = ($engine['ok'] ?? false) && ($database['ok'] ?? false);

        return [
            'status' => $ok ? 'ok' : 'degraded',
            'app' => [
                'name' => $config->getString('app.name', 'Axumatic RebarCut'),
                'env' => $config->getString('app.env', 'production'),
                'debug' => $config->getBool('app.debug'),
                'php' => PHP_VERSION,
            ],
            'engine' => [
                'python_bin' => $config->getString('python.bin', ''),
                'project_root' => $config->getString('python.project_root', ''),
                'time_budget_s' => $config->getInt('python.time_budget_s', 30),
                ...$engine,
            ],
            'database' => [
                'dsn' => \App\Support\Database::dsn($config),
                ...$database,
            ],
            'limits' => [
                'max_upload_bytes' => $config->getInt('limits.max_upload_bytes', 10485760),
                'max_rows' => $config->getInt('limits.max_rows', 20000),
                'max_groups' => $config->getInt('limits.max_groups', 20),
                'max_pieces' => $config->getInt('limits.max_pieces', 20000),
            ],
        ];
    }

    /** @return array<string,mixed> */
    private static function run(callable $check): array
    {
        try {
            return $check();
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => $e->getMessage()];
        }
    }

    /**
     * Turn the output of `optimizer/health_probe.py` into an engine status.
     *
     * This is the check that matters: it proves the interpreter starts AND that
     * OR-Tools imports with a working LP solver in the environment PHP actually
     * launches — not that a file exists at some path.
     */
    public static function parseProbe(ProcessResult $result, string $bin): array
    {
        if ($result->timedOut) {
            return [
                'ok' => false,
                'executed' => true,
                'detail' => 'The environment probe timed out (' . $result->describe() . ').',
            ];
        }

        $data = $result->json();
        if ($data === null) {
            $excerpt = trim($result->stdout) === ''
                ? $result->stderrExcerpt(300)
                : substr(trim($result->stdout), 0, 300);
            return [
                'ok' => false,
                'executed' => true,
                'detail' => 'The interpreter ran but did not return JSON: ' . ($excerpt === '' ? '(no output)' : $excerpt),
            ];
        }

        $ortools = $data['ortools'] ?? null;
        $solvers = is_array($data['solvers'] ?? null) ? $data['solvers'] : [];
        $python = is_string($data['python'] ?? null) ? $data['python'] : null;

        if (($data['ok'] ?? false) !== true) {
            return [
                'ok' => false,
                'executed' => true,
                'python' => $python,
                'ortools' => is_string($ortools) ? $ortools : null,
                'solvers' => $solvers,
                'detail' => 'The engine is not usable: ' . (string) ($data['error'] ?? 'unknown error'),
            ];
        }

        if (!is_string($ortools) || $ortools === '') {
            return [
                'ok' => false,
                'executed' => true,
                'python' => $python,
                'detail' => 'Python ' . (string) $python . ' runs, but OR-Tools is not installed in it.',
            ];
        }

        if (($solvers['glop'] ?? false) !== true) {
            return [
                'ok' => false,
                'executed' => true,
                'python' => $python,
                'ortools' => $ortools,
                'solvers' => $solvers,
                'detail' => 'OR-Tools ' . $ortools . ' loaded but the GLOP LP solver is unavailable.',
            ];
        }

        $solverList = implode('/', array_keys(array_filter($solvers)));

        return [
            'ok' => true,
            'executed' => true,
            'python' => $python,
            'ortools' => $ortools,
            'solvers' => $solvers,
            'detail' => sprintf('Python %s with OR-Tools %s (%s)', (string) $python, $ortools, $solverList),
            'executable' => $bin,
        ];
    }

    /**
     * Fallback engine check, used only when the PHP build has no proc_open: does
     * the configured interpreter exist? It reports `executed => false` so nobody
     * mistakes a file check for a working engine (/api/health prefers parseProbe).
     */
    public static function pythonExists(string $bin): array
    {
        if ($bin === '') {
            return ['ok' => false, 'detail' => 'PYTHON_BIN is not set in .env'];
        }
        if (!is_file($bin)) {
            return ['ok' => false, 'detail' => 'Interpreter not found at the configured path'];
        }
        // Executability is reported, not enforced: permission bits are
        // unreliable on Windows and on mounts that ignore the x bit. A real
        // failure surfaces when PythonRunner executes it (Phase 2).
        $executable = self::isWindows() ? true : is_executable($bin);
        return [
            'ok' => true,
            'detail' => 'interpreter present (not executed)',
            'executable' => $executable,
        ];
    }

    private static function isWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows' || DIRECTORY_SEPARATOR === '\\';
    }
}
