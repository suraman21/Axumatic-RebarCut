<?php

/**
 * Front-controller smoke test.
 *
 *   php tests/php/smoke.php
 *
 * Boots public/index.php with a simulated request and checks that:
 *   - routing reaches /api/health,
 *   - the response is a JSON envelope (never HTML, never a stack trace),
 *   - a missing database or interpreter degrades to status "degraded"/503
 *     instead of crashing.
 *
 * Unlike run.php this exercises the whole bootstrap, but it talks to whatever
 * .env points at, so it is not part of the deterministic unit suite.
 */

declare(strict_types=1);

$base = dirname(__DIR__, 2);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/api/health';
$_SERVER['SCRIPT_NAME'] = '/index.php';

ob_start();
try {
    require $base . '/public/index.php';
} catch (Throwable $e) {
    ob_end_clean();
    fwrite(STDERR, "front controller threw: " . $e->getMessage() . "\n");
    exit(1);
}
$body = (string) ob_get_clean();

$decoded = json_decode($body, true);
$problems = [];

if (!is_array($decoded)) {
    $problems[] = 'response is not JSON: ' . substr($body, 0, 200);
} else {
    foreach (['status', 'app', 'engine', 'database'] as $key) {
        if (!array_key_exists($key, $decoded)) {
            $problems[] = "missing key '$key' in health payload";
        }
    }
    if (isset($decoded['status']) && !in_array($decoded['status'], ['ok', 'degraded'], true)) {
        $problems[] = "unexpected status: " . var_export($decoded['status'], true);
    }
    if (str_contains($body, 'Stack trace') || str_contains($body, '.php')) {
        $problems[] = 'response leaks a path or stack trace';
    }
}

// Second request: the product page. It must be HTML (built bundle or the
// "front end not built" page), never the JSON envelope it used to be.
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SCRIPT_NAME'] = '/index.php';

ob_start();
try {
    require $base . '/public/index.php';
} catch (Throwable $e) {
    ob_end_clean();
    fwrite(STDERR, "front controller threw on /: " . $e->getMessage() . "\n");
    exit(1);
}
$homeBody = (string) ob_get_clean();

if (!str_contains(strtolower($homeBody), '<!doctype html>')) {
    $problems[] = 'GET / did not return an HTML document: ' . substr($homeBody, 0, 120);
}
if (str_contains($homeBody, 'Stack trace')) {
    $problems[] = 'GET / leaks a stack trace';
}

$status = $decoded['status'] ?? '?';
echo "front controller smoke: ";
echo $problems === [] ? "PASS (status={$status})\n" : "FAIL\n";

foreach ($problems as $problem) {
    echo "  - " . $problem . "\n";
}
if ($problems !== []) {
    echo "\nBody:\n" . substr($body, 0, 600) . "\n";
    exit(1);
}
exit(0);
