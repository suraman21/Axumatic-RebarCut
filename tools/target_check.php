<?php

/**
 * Read-only, version-neutral target-framework environment check.
 *
 * Run from cPanel Terminal or SSH after selecting the target PHP version:
 *
 *     php tools/target_check.php
 *
 * The command prints one JSON document and exits 1 when a target gate fails.
 * It does not install packages, connect to the database, or change files. Web
 * requests are refused so server paths and runtime details are not exposed.
 * Target metadata and requirements come from config/laravel.php. The former
 * tools/laravel13_check.php entry point delegates to this version-neutral probe.
 */

declare(strict_types=1);

use App\Support\TargetRequirements;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("403 Forbidden. Run this probe from the command line.\n");
}

require __DIR__ . '/../bootstrap/autoload.php';

$target = require __DIR__ . '/../config/laravel.php';
$validTarget = is_array($target)
    && isset($target['framework'], $target['version'], $target['minimum_php_version_id'], $target['required_extensions'])
    && is_string($target['framework'])
    && trim($target['framework']) !== ''
    && is_string($target['version'])
    && trim($target['version']) !== ''
    && is_int($target['minimum_php_version_id'])
    && $target['minimum_php_version_id'] > 0
    && is_array($target['required_extensions'])
    && array_is_list($target['required_extensions']);

if ($validTarget) {
    foreach ($target['required_extensions'] as $extension) {
        if (!is_string($extension) || trim($extension) === '') {
            $validTarget = false;
            break;
        }
    }
}

if (!$validTarget) {
    fwrite(STDERR, "Invalid target configuration in config/laravel.php.\n");
    exit(1);
}

$storage = getenv('STORAGE_PATH');
$storage = is_string($storage) && trim($storage) !== ''
    ? $storage
    : __DIR__ . '/../storage';
$storageWritable = is_dir($storage) && is_writable($storage);

$result = TargetRequirements::evaluate(
    PHP_VERSION_ID,
    get_loaded_extensions(),
    $storageWritable,
    $target,
);
$failed = array_values(array_filter(
    $result['checks'],
    static fn (array $check): bool => $check['status'] === 'FAIL',
));
$targetName = $target['framework'] . ' ' . $target['version'];

$payload = [
    'target' => $targetName,
    'ran_at' => gmdate('c'),
    'php_version' => PHP_VERSION,
    'checks' => $result['checks'],
    'verdict' => $failed === []
        ? 'PASS: the PHP runtime and storage satisfy the initial ' . $targetName . ' gates.'
        : 'FAIL: ' . count($failed) . ' initial ' . $targetName . ' gate(s) failed.',
];

echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
exit($failed === [] ? 0 : 1);
