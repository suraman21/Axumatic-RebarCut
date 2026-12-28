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
 * opens the produced file with openpyxl (`tools/export_check.py`) to prove Excel
 * and LibreOffice can read it, not just our own parser.
 */

declare(strict_types=1);

require __DIR__ . '/../bootstrap/autoload.php';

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

/**
 * A plan in the shape SchedulesApi::plan() returns, from the committed fixtures.
 *
 * @return array<string,mixed>
 */
function plan_from_fixtures(string $stock): array
{
    $job = json_decode((string) file_get_contents(__DIR__ . '/../tests/fixtures/bbs/job-' . $stock . '.json'), true);
    $engine = json_decode((string) file_get_contents(__DIR__ . '/../tests/fixtures/bbs/engine-' . $stock . '.json'), true);
    if (!is_array($job) || !is_array($engine)) {
        fwrite(STDERR, "No recorded result for stock '{$stock}'.\n");
        exit(2);
    }

    $summary = (new ResultValidator())->validate($job, $engine)->toArray();

    return [
        'id' => '9c1e7d0b4a5f4c2e9b8d6a1f3c7e5d24',
        'upload_id' => '2f7c9a41b0e34d6f8a1c5d0e7b9a2c33',
        'filename' => 'axumatic-footing-reinforcement-schedule.xlsx',
        'created_at' => '2026-12-28T09:15:04Z',
        'stock_len_mm' => (int) ($job['stock_len_mm'] ?? 0),
        'params' => [
            'stock_len_mm' => (int) ($job['stock_len_mm'] ?? 0),
            'kerf_mm' => (int) ($job['kerf_mm'] ?? 0),
            'trim_mm' => (int) ($job['trim_mm'] ?? 0),
            'min_reusable_offcut_mm' => (int) ($job['min_reusable_offcut_mm'] ?? 0),
            'sheet_index' => 0,
            'default_grade' => 'B500BWR',
            'length_unit' => 'mm',
        ],
        'preview' => $summary['preview'] ?? [],
        'answer' => (string) ($summary['answer'] ?? ''),
        'optimality' => array_values(array_unique(array_map(
            static fn (array $group): string => (string) ($group['optimality'] ?? ''),
            $summary['groups'] ?? []
        ))),
        'groups' => $summary['groups'] ?? [],
        'totals' => $summary['totals'] ?? [],
        'fingerprint' => 'abc123def456',
    ];
}

$options = arguments($argv);
$out = $options['out'];
if ($out === null) {
    fwrite(STDERR, "Usage: php tools/export.php --out <file|-> [--stock 6m|12m]\n");
    exit(2);
}

$bytes = CuttingPlanWorkbook::build(plan_from_fixtures((string) $options['stock']));

if ($out === '-') {
    echo base64_encode($bytes), "\n";
    exit(0);
}

if (file_put_contents($out, $bytes) === false) {
    fwrite(STDERR, "Could not write {$out}\n");
    exit(1);
}

printf("wrote %s (%d bytes, %d KB)\n", $out, strlen($bytes), (int) round(strlen($bytes) / 1024));
