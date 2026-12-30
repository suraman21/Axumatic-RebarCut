<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use PDOException;

/**
 * PDO access with a testable DSN builder.
 *
 * `dsn()` is pure so it can be asserted without a driver (the agent's sandbox
 * has no MySQL driver — see docs/LOCAL-SETUP.md §8). `ping()` is the real
 * connection used by /api/health; failures are reported, never fatal.
 */
final class Database
{
    private static ?PDO $connection = null;

    public static function dsn(Config $config): string
    {
        $host = $config->getString('db.host', '127.0.0.1');
        $port = $config->getInt('db.port', 3306);
        $name = $config->getString('db.database', '');
        $charset = $config->getString('db.charset', 'utf8mb4');

        return sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $name, $charset);
    }

    public static function pdo(Config $config): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }
        self::$connection = new PDO(
            self::dsn($config),
            $config->getString('db.username', ''),
            $config->getString('db.password', ''),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
        return self::$connection;
    }

    /** @return array{ok:bool,server?:string,error?:string} */
    public static function ping(Config $config): array
    {
        try {
            $pdo = self::pdo($config);
            $version = $pdo->query('SELECT VERSION()')?->fetchColumn();
            return ['ok' => true, 'server' => is_string($version) ? $version : 'unknown'];
        } catch (PDOException $e) {
            return ['ok' => false, 'error' => self::safeMessage($e)];
        }
    }

    /**
     * Strip credentials and file paths from a driver message before it can
     * reach a browser. Local development keeps the detail; production does not.
     */
    public static function safeMessage(\Throwable $e, bool $verbose = false): string
    {
        if ($verbose) {
            return $e->getMessage();
        }
        $message = $e->getMessage();
        // Drop driver codes like SQLSTATE[HY000] [1045] ...
        $message = preg_replace('/\{[^}]*\}|\[[^\]]*\]/', '', (string) $message) ?? '';
        // Mask who we tried to connect as, and never echo a password hint.
        $message = preg_replace('/for user\s+\S+/i', 'for user ***', (string) $message) ?? '';
        $message = preg_replace('/using password[^,;]*/i', '', (string) $message) ?? '';
        $message = trim(preg_replace('/\s+/', ' ', $message) ?? '');
        return $message === '' ? 'Database connection failed.' : $message;
    }
}
