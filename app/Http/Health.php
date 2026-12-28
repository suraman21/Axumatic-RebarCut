<?php

declare(strict_types=1);

namespace App\Http;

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
     * Default engine check: does the configured interpreter exist?
     * Executing it needs proc_open, which is Phase 2 (PythonRunner); this check
     * stays honest by reporting what it actually verified.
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
