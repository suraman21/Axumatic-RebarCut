<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Tiny .env reader.
 *
 * Supports: KEY=VALUE, blank lines, `#` comments, optional single or double
 * quotes around the value, and Windows or POSIX line endings. Values are taken
 * literally after quote stripping (no variable expansion) so a password with
 * `$` or `\` behaves as typed.
 */
final class Env
{
    /** @return array<string,string> */
    public static function parse(string $contents): array
    {
        $vars = [];
        $lines = preg_split('/\r\n|\r|\n/', $contents) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = substr($line, 7);
            }
            if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/', $line, $m)) {
                continue;
            }
            $key = $m[1];
            $value = $m[2];

            $len = strlen($value);
            if ($len >= 2) {
                $first = $value[0];
                $last = $value[$len - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }
            $vars[$key] = $value;
        }

        return $vars;
    }

    /**
     * Load a .env file into the process environment. Missing file is not an
     * error: production uses real environment variables, local dev uses .env.
     *
     * @return array<string,string> the variables that were applied
     */
    public static function load(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            return [];
        }
        $vars = self::parse($raw);
        self::apply($vars);
        return $vars;
    }

    /** @param array<string,string> $vars */
    public static function apply(array $vars): void
    {
        foreach ($vars as $key => $value) {
            if (getenv($key) === false || getenv($key) === '') {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $value = getenv($key);
        // Laravel's Dotenv repository may populate $_ENV/$_SERVER without
        // calling putenv(). Keep the legacy reader usable in both runtimes.
        if ($value === false || $value === '') {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
        }
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (!is_scalar($value)) {
            return $default;
        }

        return (string) $value;
    }

    public static function getInt(string $key, int $default): int
    {
        $value = self::get($key);
        if ($value === null || !preg_match('/^-?\d+$/', trim($value))) {
            return $default;
        }
        return (int) $value;
    }

    public static function getBool(string $key, bool $default = false): bool
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }
        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }
}
