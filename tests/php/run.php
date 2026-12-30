<?php

/**
 * Dependency-free PHP test runner.
 *
 *   php tests/php/run.php          # summary
 *   php tests/php/run.php -v       # per-test output
 *
 * Each *Test.php file returns an array of ['description' => callable].
 * No Composer, no PHPUnit, no extensions — deliberately, so this suite runs
 * anywhere PHP 8.2+ runs, including the agent's sandbox.
 */

declare(strict_types=1);

require __DIR__ . '/../../bootstrap/autoload.php';
require __DIR__ . '/Assert.php';

$verbose = in_array('-v', $argv ?? [], true);

$files = glob(__DIR__ . '/*Test.php') ?: [];
sort($files);

$failures = [];
$tests = 0;
$started = hrtime(true);

foreach ($files as $file) {
    $suite = basename($file, '.php');
    $cases = require $file;
    if (!is_array($cases)) {
        $failures[] = [$suite, 'suite did not return an array', ''];
        continue;
    }
    if ($verbose) {
        echo $suite . "\n";
    }
    foreach ($cases as $description => $case) {
        $tests++;
        try {
            $case();
            if ($verbose) {
                echo '  ok   ' . $description . "\n";
            }
        } catch (\Throwable $e) {
            $failures[] = [$suite . ' :: ' . $description, $e->getMessage(), (string) $e->getLine()];
            echo '  FAIL ' . $suite . ' :: ' . $description . "\n";
        }
    }
}

$elapsedMs = (hrtime(true) - $started) / 1e6;

printf(
    "\nPHP %s | %d tests | %d assertions | %d failure(s) | %.0f ms\n",
    PHP_VERSION,
    $tests,
    \Tests\Assert::$count,
    count($failures),
    $elapsedMs
);

foreach ($failures as [$name, $message, $line]) {
    echo "\n--- " . $name . " (line " . $line . ")\n" . $message . "\n";
}

exit($failures === [] ? 0 : 1);
