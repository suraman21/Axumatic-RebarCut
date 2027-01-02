<?php

/**
 * Real PHP → Python import-format contract check.
 *
 * Run from the repository root with native PHP:
 *   php tests/e2e/import_formats.php
 *
 * In the sandbox, the same script can be run through the host-proc_open WASM
 * bridge. It uses the project's real PythonRunner/PythonBbsReader, not a fake
 * reader. The temporary files are removed when the script exits.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/bootstrap/autoload.php';

use App\Import\ImportException;
use App\Import\PythonBbsReader;
use App\Process\PythonRunner;

$root = dirname(__DIR__, 2);
$dir = sys_get_temp_dir() . '/axumatic-import-formats-' . bin2hex(random_bytes(4));
if (!mkdir($dir, 0777, true) && !is_dir($dir)) {
    throw new RuntimeException('could not create the import-format test directory');
}
register_shutdown_function(static function () use ($dir): void {
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
});

$fixture = $root . '/tests/fixtures/bbs/footing-schedule.xlsx';
$delimited = "Member,Dia,Length,Qty\nF1,12,2350,16\nF1,12,2950,12\n";
$files = [
    'xlsx' => $dir . '/schedule.xlsx',
    'xlsm' => $dir . '/schedule.xlsm',
    'csv' => $dir . '/schedule.csv',
    'txt' => $dir . '/schedule.txt',
    'xls' => $dir . '/schedule.xls',
    'tsv' => $dir . '/schedule.tsv',
];
copy($fixture, $files['xlsx']);
copy($fixture, $files['xlsm']);
copy($fixture, $files['xls']);
foreach (['csv', 'txt', 'tsv'] as $type) {
    file_put_contents($files[$type], $delimited);
}

$python = getenv('PYTHON_BIN');
if ($python === false || $python === '') {
    $python = PHP_OS_FAMILY === 'Windows'
        ? $root . '/.venv/Scripts/python.exe'
        : $root . '/.venv/bin/python';
}
$runner = new PythonRunner($python, $root, 60.0);
$reader = new PythonBbsReader($runner, 60.0);
$result = [];
$failed = false;

foreach ($files as $type => $path) {
    try {
        $parsed = $reader->parse($path);
        $result[$type] = [
            'ok' => true,
            'rows' => $parsed['stats']['rows'],
            'pieces' => $parsed['stats']['pieces'],
        ];
    } catch (ImportException $error) {
        $result[$type] = ['ok' => false, 'code' => $error->errorCode, 'detail' => $error->detail];
    } catch (Throwable $error) {
        $result[$type] = ['ok' => false, 'code' => 'E9000', 'detail' => $error->getMessage()];
    }
}

$expected = [
    'xlsx' => [true, 8, 104],
    'xlsm' => [true, 8, 104],
    'csv' => [true, 2, 28],
    'txt' => [true, 2, 28],
    'xls' => [false, null, null],
    'tsv' => [false, null, null],
];
foreach ($expected as $type => [$ok, $rows, $pieces]) {
    $actual = $result[$type];
    if ($actual['ok'] !== $ok) {
        $failed = true;
    }
    if ($ok && ($actual['rows'] !== $rows || $actual['pieces'] !== $pieces)) {
        $failed = true;
    }
    if (!$ok && $actual['code'] !== 'E1001') {
        $failed = true;
    }
}

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
exit($failed ? 1 : 0);
