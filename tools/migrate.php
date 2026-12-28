<?php

/**
 * Forward-only migration runner.
 *
 *   php tools/migrate.php            apply pending migrations
 *   php tools/migrate.php --status   list applied/pending without changing anything
 *
 * Why not a framework's migrator: this has to run on a shared host with no
 * Composer install and no console framework, and the project needs exactly two
 * guarantees — statements run in order, and an already-applied file can never
 * change silently. Both are decided by App\Support\MigrationSet (unit-tested);
 * this file only talks to the database.
 *
 * Exit codes: 0 ok · 1 failure (connection, bad plan, SQL error).
 */

declare(strict_types=1);

use App\Support\Config;
use App\Support\Database;
use App\Support\Env;
use App\Support\MigrationSet;
use App\Support\SqlSplitter;

require __DIR__ . '/../bootstrap/autoload.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("migrate.php is a command-line tool.\n");
}

$statusOnly = in_array('--status', $argv ?? [], true);

Env::load(APP_BASE_PATH . '/.env');
$config = Config::load(APP_BASE_PATH . '/config/app.php');

$migrationsDir = APP_BASE_PATH . '/database/migrations';
$paths = glob($migrationsDir . '/*.sql') ?: [];

if ($paths === []) {
    fwrite(STDERR, "No migration files found in database/migrations.\n");
    exit(1);
}

/** @var array<string,string> $contents name => sql */
$contents = [];
foreach ($paths as $path) {
    $contents[basename($path)] = (string) file_get_contents($path);
}
ksort($contents, SORT_STRING);

try {
    $pdo = Database::pdo($config);
} catch (Throwable $e) {
    fwrite(STDERR, 'Cannot connect to the database: ' . Database::safeMessage($e, $config->isLocal()) . "\n");
    fwrite(STDERR, "Check DB_HOST / DB_PORT / DB_DATABASE / DB_USERNAME / DB_PASSWORD in .env,\n");
    fwrite(STDERR, "and that the database already exists (cPanel: MySQL Databases).\n");
    exit(1);
}

try {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS schema_migrations (
            name       VARCHAR(191) NOT NULL,
            checksum   CHAR(64)     NOT NULL,
            applied_at DATETIME     NOT NULL,
            PRIMARY KEY (name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
} catch (Throwable $e) {
    fwrite(STDERR, 'Cannot create schema_migrations: ' . Database::safeMessage($e, $config->isLocal()) . "\n");
    exit(1);
}

/** @var array<string,string> $applied name => checksum */
$applied = [];
foreach ($pdo->query('SELECT name, checksum FROM schema_migrations') ?: [] as $row) {
    $applied[(string) $row['name']] = (string) $row['checksum'];
}

$plan = MigrationSet::plan($contents, $applied);

// A changed file or a badly named file means the plan is unsafe: refuse to run
// anything rather than apply the rest and leave the schema half-described.
foreach ($plan['problems'] as $problem) {
    fwrite(STDERR, '[FAIL] ' . $problem . "\n");
}
if ($plan['blocked']) {
    fwrite(STDERR, "Nothing was applied.\n");
    exit(1);
}

if ($statusOnly) {
    foreach ($plan['steps'] as $step) {
        echo sprintf("[%s] %s\n", $step['state'] === 'pending' ? 'todo' : ' ok ', $step['name']);
    }
    echo sprintf("\n%d applied, %d pending.\n", count($plan['steps']) - $plan['pending'], $plan['pending']);
    exit(0);
}

$appliedCount = 0;
$skippedCount = 0;

foreach ($plan['steps'] as $step) {
    $name = $step['name'];

    if ($step['state'] === 'applied') {
        $skippedCount++;
        echo sprintf("[skip] %s (already applied)\n", $name);
        continue;
    }

    $statements = SqlSplitter::split($contents[$name]);
    if ($statements === []) {
        fwrite(STDERR, sprintf("[FAIL] %s contains no runnable statements.\n", $name));
        exit(1);
    }

    echo sprintf("[run ] %s (%d statement%s)\n", $name, count($statements), count($statements) === 1 ? '' : 's');

    foreach ($statements as $index => $statement) {
        try {
            $pdo->exec($statement);
        } catch (Throwable $e) {
            fwrite(STDERR, sprintf(
                "[FAIL] %s, statement %d of %d:\n       %s\n       SQL: %s\n",
                $name,
                $index + 1,
                count($statements),
                Database::safeMessage($e, $config->isLocal()),
                substr(preg_replace('/\s+/', ' ', $statement) ?? '', 0, 200)
            ));
            // MySQL DDL is not transactional, so the statements that already
            // ran in this file stay. Later migrations are not attempted: they
            // assume this file succeeded.
            fwrite(STDERR, "Stopped. Fix the file, then rename it or restore it exactly.\n");
            exit(1);
        }
    }

    $insert = $pdo->prepare('INSERT INTO schema_migrations (name, checksum, applied_at) VALUES (?, ?, UTC_TIMESTAMP())');
    $insert->execute([$name, $step['checksum']]);
    $appliedCount++;
}

echo sprintf("\nApplied %d, skipped %d, failed 0.\n", $appliedCount, $skippedCount);
exit(0);
