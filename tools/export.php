<?php

/**
 * Render the cutting-plan workbook from the recorded fixtures, without a
 * browser and without the HTTP layer.
 *
 *   php tools/export.php --out cutting-plan.xlsx
 *   php tools/export.php --stock 9000 --out cutting-plan-9m.xlsx
 *   php tools/export.php --out -            # base64 on stdout, for checks
 *
 * Why this exists: the .xlsx writer is pure PHP with no extensions, so it can be
 * verified anywhere PHP runs. `tests/php` checks its XML; the sandbox additionally
 * opens the produced file with openpyxl (`tools/export_check.py`) as an independent
 * cell/package reader. That does not replace visual confirmation in Excel or
 * LibreOffice.
 */

declare(strict_types=1);

require __DIR__ . '/../bootstrap/autoload.php';
require __DIR__ . '/fixture_plan.php';

use App\Job\ResultValidator;
use App\Spreadsheet\CuttingPlanWorkbook;

/** @return array<string,string|null> */
function arguments(array $argv): array
{
    $options = ['out' => null, 'stock' => '12m'];

    for ($index = 1; $index < count($argv); $index++) {
        $argument = $argv[$index];
        if (!str_starts_with($argument, '--')) {
            continue;
        }
        $name = substr($argument, 2);
        $value = $argv[$index + 1] ?? null;
        if ($value === null || str_starts_with($value, '--')) {
            fwrite(STDERR, "Missing value for --{$name}\n");
            exit(2);
        }
        $options[$name] = $value;
        $index++;
    }

    return $options;
}

$options = arguments($argv);
$out = $options['out'];
if ($out === null) {
    fwrite(STDERR, "Usage: php tools/export.php --out <file|-> [--stock 6m|12m]\n");
    exit(2);
}

$bytes = CuttingPlanWorkbook::build(fixture_plan((string) $options['stock']));

if ($out === '-') {
    echo base64_encode($bytes), "\n";
    exit(0);
}

if (file_put_contents($out, $bytes) === false) {
    fwrite(STDERR, "Could not write {$out}\n");
    exit(1);
}

printf("wrote %s (%d bytes, %d KB)\n", $out, strlen($bytes), (int) round(strlen($bytes) / 1024));
