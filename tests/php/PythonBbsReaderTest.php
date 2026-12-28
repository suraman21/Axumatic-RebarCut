<?php

declare(strict_types=1);

use App\Import\ImportException;
use App\Import\PythonBbsReader;
use App\Process\ProcessResult;
use Tests\Assert;

require_once __DIR__ . '/Support/Fakes.php';

use function Tests\Support\fixture;

return [
    'parse maps recorded reader output without leaking raw JSON' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode(fixture('parsed.json'), JSON_THROW_ON_ERROR)),
        ]);
        $payload = (new PythonBbsReader($runner))->parse('/tmp/schedule.xlsx', 0, ['length_mm' => 6], 'B500BWR');

        Assert::same(8, count($payload['rows']));
        Assert::same(104, $payload['stats']['pieces']);
        Assert::same('mm', $payload['units']['length']);
        Assert::same(2, $payload['header']['row_index']);
        Assert::same('Reinforcement Schedule', $payload['sheet']['name']);
        Assert::same(2350, $payload['rows'][0]['length_mm']);
        Assert::same([], $payload['rows'][0]['problems']);

        $call = $runner->lastCall();
        Assert::notNull($call);
        Assert::same(
            ['-m', 'optimizer.bbs', 'parse', '--file', '/tmp/schedule.xlsx', '--sheet', '0', '--out', '-', '--grade', 'B500BWR', '--map', 'length_mm=6'],
            $call['arguments'],
            'the module path must be part of the invocation'
        );
        Assert::same(30.0, $call['timeout']);
    },

    'both subcommands are invoked as python -m optimizer.bbs' => static function (): void {
        $payload = json_encode(['ok' => true, 'rows' => [], 'sheets' => []], JSON_THROW_ON_ERROR);
        $runner = new \Tests\Support\FakeRunner([new ProcessResult(0, $payload)]);
        (new PythonBbsReader($runner))->parse('/tmp/x.xlsx');
        Assert::same(['-m', 'optimizer.bbs', 'parse'], array_slice($runner->lastCall()['arguments'], 0, 3));

        $runner2 = new \Tests\Support\FakeRunner([new ProcessResult(0, $payload)]);
        try {
            (new PythonBbsReader($runner2))->inspect('/tmp/x.xlsx');
        } catch (\App\Import\ImportException) {
            // no sheets in the payload: the argv is what this test is about
        }
        Assert::same(['-m', 'optimizer.bbs', 'inspect'], array_slice($runner2->lastCall()['arguments'], 0, 3));
    },

    'inspect returns sheets with a proposed header' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode([
                'ok' => true,
                'format' => 'xlsx',
                'sheets' => [[
                    'index' => 0,
                    'name' => 'Reinforcement Schedule',
                    'detected_rows' => 12,
                    'header' => [
                        'row_index' => 2,
                        'columns' => ['length_mm' => 6, 'quantity' => 5],
                        'headers' => ['Footing ID', 'Cutting Length (mm)'],
                        'missing' => [],
                    ],
                    'sample_rows' => [['F1', '2350']],
                ]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $result = (new PythonBbsReader($runner))->inspect('/tmp/schedule.xlsx');
        Assert::same('xlsx', $result['format']);
        Assert::same(1, count($result['sheets']));
        Assert::same(2, $result['sheets'][0]['header']['row_index']);
        Assert::same(['F1', '2350'], $result['sheets'][0]['sample_rows'][0]);
    },

    'reader error codes map onto the error catalogue' => static function (): void {
        $cases = [
            'unreadable_workbook' => 'E1003',
            'unsupported_format' => 'E1001',
            'no_header' => 'E2001',
            'missing_columns' => 'E2002',
            'bad_mapping' => 'E2002',
            'something_new' => 'E1003',
        ];

        foreach ($cases as $readerCode => $expected) {
            $runner = new \Tests\Support\FakeRunner([
                new ProcessResult(2, json_encode(['ok' => false, 'error' => ['code' => $readerCode, 'message' => 'nope']], JSON_THROW_ON_ERROR)),
            ]);
            $thrown = Assert::throws(static fn () => (new PythonBbsReader($runner))->parse('/tmp/x.xlsx'));
            Assert::same($expected, $thrown->errorCode, $readerCode);
        }
    },

    'a crash, a timeout and a truncated stream all read as "could not be read"' => static function (): void {
        $results = [
            new ProcessResult(4, '', 'Traceback (most recent call last)'),
            new ProcessResult(-1, '', '', timedOut: true, durationMs: 30000),
            new ProcessResult(0, '{"ok":true,"rows":[', '', false, 12.0, true),
        ];

        foreach ($results as $result) {
            $runner = new \Tests\Support\FakeRunner([$result]);
            $thrown = Assert::throws(static fn () => (new PythonBbsReader($runner))->parse('/tmp/x.xlsx'));
            Assert::same('E1003', $thrown->errorCode);
            Assert::true($thrown->detail !== '', 'a detail line is always present');
            Assert::false(str_contains($thrown->detail, 'Traceback'), 'tracebacks never reach the detail');
        }
    },

    'a zero exit with garbage output is still an error' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([new ProcessResult(0, 'OK')]);
        $thrown = Assert::throws(static fn () => (new PythonBbsReader($runner))->inspect('/tmp/x.xlsx'));
        Assert::same('E1003', $thrown->errorCode);
    },

    'rows are sanitised: non-int numbers become null, control characters stripped' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode([
                'ok' => true,
                'rows' => [[
                    'source_row' => 3,
                    'bar_mark' => "A\x001",
                    'member_ref' => 'F1',
                    'diameter_mm' => '12',
                    'length_mm' => 2350,
                    'quantity' => 2.5,
                    'grade' => 'B500BWR',
                    'spacing_mm' => null,
                    'notes' => '',
                    'raw' => ['Dia' => 12],
                    'problems' => [['field' => 'diameter_mm', 'code' => 'not_a_number', 'value' => 'x']],
                ]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $row = (new PythonBbsReader($runner))->parse('/tmp/x.xlsx')['rows'][0];
        Assert::null($row['diameter_mm'], 'a string diameter is not accepted from the child');
        Assert::null($row['quantity'], 'a fractional quantity is not accepted from the child');
        Assert::same(2350, $row['length_mm']);
        Assert::same('A1', $row['bar_mark']);
        Assert::same('not_a_number', $row['problems'][0]['code']);
    },

    'sheet index and unit are passed through only when asked for' => static function (): void {
        $empty = static fn (): ProcessResult => new ProcessResult(
            0,
            json_encode(['ok' => true, 'rows' => [], 'units' => ['length' => 'furlong']], JSON_THROW_ON_ERROR)
        );

        $runner = new \Tests\Support\FakeRunner([$empty()]);
        (new PythonBbsReader($runner))->parse('/tmp/x.csv', 2, [], '', 'm');
        $arguments = $runner->lastCall()['arguments'];
        Assert::true(in_array('--length-unit', $arguments, true));
        Assert::true(in_array('--sheet', $arguments, true));
        Assert::same('2', $arguments[array_search('--sheet', $arguments, true) + 1]);

        $runner2 = new \Tests\Support\FakeRunner([$empty()]);
        $payload = (new PythonBbsReader($runner2))->parse('/tmp/x.csv', 0);
        Assert::false(in_array('--length-unit', $runner2->lastCall()['arguments'], true));
        Assert::false(in_array('--map', $runner2->lastCall()['arguments'], true));
        Assert::same('mm', $payload['units']['length'], 'an unknown unit falls back to millimetres');
    },
];
