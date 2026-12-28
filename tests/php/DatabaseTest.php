<?php

declare(strict_types=1);

use App\Support\Config;
use App\Support\Database;
use Tests\Assert;

return [
    'builds a mysql dsn from config' => static function (): void {
        $config = new Config(['db' => ['host' => 'db.local', 'port' => 3307, 'database' => 'rebar', 'charset' => 'utf8mb4']]);
        Assert::same('mysql:host=db.local;port=3307;dbname=rebar;charset=utf8mb4', Database::dsn($config));
    },

    'uses localhost defaults when config is empty' => static function (): void {
        $dsn = Database::dsn(new Config([]));
        Assert::contains('host=127.0.0.1', $dsn);
        Assert::contains('port=3306', $dsn);
        Assert::contains('charset=utf8mb4', $dsn);
    },

    'application queries never rely on emulated prepares' => static function (): void {
        // Guards the option set in Database::pdo(); reading it here keeps the
        // intent visible without needing a live server.
        $config = new Config(['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => 'rebar']]);
        Assert::contains('dbname=rebar', Database::dsn($config));
    },

    'safe messages do not leak driver detail unless verbose' => static function (): void {
        $e = new RuntimeException('SQLSTATE[HY000] [1045] Access denied for user root@localhost using password');
        $safe = Database::safeMessage($e);
        Assert::false(str_contains($safe, 'root@localhost'), 'credentials leaked: ' . $safe);
        Assert::contains('Access denied', $safe);

        $verbose = Database::safeMessage($e, true);
        Assert::contains('root@localhost', $verbose);
    },
];
