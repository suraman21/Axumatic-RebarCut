<?php

declare(strict_types=1);

use App\Http\SchedulesApi;
use App\Import\PythonBbsReader;
use App\Import\RowValidator;
use App\Job\JobBuilder;
use App\Job\OptimisationService;
use App\Job\ResultValidator;
use App\Process\ProcessResult;
use App\Storage\FileStore;
use Tests\Assert;

require_once __DIR__ . '/Support/Fakes.php';

use function Tests\Support\fixture;

/**
 * The parser side of the unchanged-Apply regression is recorded from a real
 * synthetic three-sheet workbook. The real API, reader, validator and preview
 * classes still perform the request and response work around that recording.
 */
return [
    'unchanged mapping keeps the flagged source row in the PHP preview' => static function (): void {
        $flow = fixture('unchanged-mapping-flow.json');
        // fixture() decodes JSON associatively; restore the one empty object
        // that ImportPreview intentionally puts on the wire as `mapping: {}`.
        $fixtureWire = static function (array $preview): string {
            if (($preview['answers']['mapping'] ?? null) === []) {
                $preview['answers']['mapping'] = new \stdClass();
            }
            return json_encode($preview, JSON_THROW_ON_ERROR);
        };
        $root = sys_get_temp_dir() . '/axumatic-import-flow-' . bin2hex(random_bytes(4));
        mkdir($root, 0o777, true);
        register_shutdown_function(static function () use ($root): void {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($root);
        });

        $store = new FileStore($root);
        $tmp = $root . '/upload.xlsx';
        file_put_contents($tmp, 'recorded parser boundary');
        $record = $store->createUpload($tmp, 'multi.xlsx', hash('sha256', 'recorded parser boundary'));

        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode($flow['parser']['automatic'], JSON_THROW_ON_ERROR)),
            new ProcessResult(0, json_encode($flow['parser']['legacy_apply'], JSON_THROW_ON_ERROR)),
            new ProcessResult(0, json_encode($flow['parser']['automatic'], JSON_THROW_ON_ERROR)),
        ]);
        $reader = new PythonBbsReader($runner);
        $validator = new RowValidator();
        $service = new OptimisationService(
            $reader,
            $runner,
            $validator,
            new JobBuilder(),
            new ResultValidator(),
            $root . '/jobs'
        );
        $api = new SchedulesApi($store, $reader, $service, $validator);

        $automatic = $api->preview($record['id'], [])['preview'];
        $legacy = $api->preview($record['id'], [
            'sheet_index' => 0,
            'mapping' => ['bar_mark' => 0, 'diameter_mm' => 1, 'length_mm' => 2, 'quantity' => 3],
            'length_unit' => 'mm',
        ])['preview'];
        // This is the request shape produced by an unchanged automatic form:
        // no sheet, mapping or unit override reaches the reader.
        $unchanged = $api->preview($record['id'], ['default_grade' => ''])['preview'];

        Assert::same(
            $fixtureWire($flow['preview']['automatic']),
            json_encode($automatic, JSON_THROW_ON_ERROR),
            'the frontend fixture must be the real API automatic preview'
        );
        Assert::same(
            $fixtureWire($flow['preview']['legacy_apply']),
            json_encode($legacy, JSON_THROW_ON_ERROR),
            'the frontend fixture must include the real legacy API preview'
        );
        Assert::same(1, $automatic['summary']['flagged_rows']);
        Assert::same(1, $automatic['summary']['needs_attention']);
        Assert::same(0, $legacy['summary']['flagged_rows'], 'the old request drops the QA sheet from scope');
        Assert::same(0, $legacy['summary']['needs_attention']);
        Assert::same(
            json_encode($automatic, JSON_THROW_ON_ERROR),
            json_encode($unchanged, JSON_THROW_ON_ERROR),
            'an unchanged apply must reproduce the complete wire preview (including empty answer objects)'
        );
        Assert::same(
            $fixtureWire($flow['preview']['unchanged_apply']),
            json_encode($unchanged, JSON_THROW_ON_ERROR),
            'the frontend fixture must include the real unchanged API preview'
        );

        $flagged = array_values(array_filter(
            $unchanged['rows'],
            static fn (array $row): bool => $row['status'] === 'flagged'
        ));
        Assert::same(1, count($flagged));
        Assert::same('QA Exceptions', $flagged[0]['sheet_name']);
        Assert::same(2, $flagged[0]['sheet_index']);
        Assert::same(3, $flagged[0]['source_row']);
        Assert::same('N/A', $flagged[0]['raw']['Quantity']);
        Assert::same('not_a_number', $flagged[0]['problems'][0]['code']);
        Assert::contains('Manual mapping', $flagged[0]['problems'][0]['remedy']);

        $arguments = array_column($runner->calls, 'arguments');
        Assert::same(
            ['-m', 'optimizer.bbs', 'parse', '--file', $store->sourcePath($record), '--out', '-'],
            $arguments[2],
            'the fixed request must not invent sheet, mapping or unit answers'
        );
        Assert::true(in_array('--sheet', $arguments[1], true), 'the legacy request really did pin sheet 0');
        Assert::true(in_array('--map', $arguments[1], true), 'the legacy request really did override columns');
    },
];
