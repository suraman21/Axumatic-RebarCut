<?php

/**
 * A plan in the shape `SchedulesApi::plan()` returns, built from the committed
 * fixtures — the same input the workbook, the CSV and the PDF render.
 *
 * Shared by `tools/export.php` (xlsx) and `tools/export_pdf.php` (PDF) so the two
 * files cannot drift apart: both must lay out the same plan.
 */

declare(strict_types=1);

use App\Job\ResultValidator;

require_once __DIR__ . '/../bootstrap/autoload.php';

/**
 * A plan in the shape SchedulesApi::plan() returns, from the committed fixtures.
 *
 * @return array<string,mixed>
 */
function fixture_plan(string $stock): array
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
