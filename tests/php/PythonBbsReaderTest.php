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
            ['-m', 'optimizer.bbs', 'parse', '--file', '/tmp/schedule.xlsx', '--out', '-', '--sheet', '0', '--grade', 'B500BWR', '--map', 'length_mm=6'],
            $call['arguments'],
            'the module path must be part of the invocation'
        );
        Assert::same(30.0, $call['timeout']);
    },

    'skipped subtotal rows, inferred columns and half tables are carried through' => static function (): void {
        $raw = [
            'ok' => true,
            'sheet' => ['index' => 0, 'name' => 'BBS'],
            'header' => ['row_index' => 3, 'columns' => [], 'headers' => ['Item', 'Mark']],
            'units' => ['length' => 'mm', 'unit' => 'mm'],
            'rows' => [],
            'columns' => [
                'diameter_mm' => ['column' => 0, 'header' => 'Item', 'match' => 'inferred'],
            ],
            'tables' => [
                ['header_row' => 3, 'rows' => 2, 'inferred' => ['diameter_mm'], 'segment' => null],
                ['header_row' => 3, 'rows' => 2, 'inferred' => [], 'segment' => [2, 2]],
            ],
            'tables_incomplete' => [
                ['header_row' => 14, 'missing' => ['quantity'], 'inferred' => []],
            ],
            'skipped' => [
                ['source_row' => 7, 'label' => 'SUB TOTAL', 'text' => 'SUB TOTAL 76', 'value' => 76],
            ],
            'attention' => [
                [
                    'code' => 'summary_rows_skipped',
                    'kind' => 'skipped',
                    'rows' => 1,
                    'details' => [['source_row' => 7, 'label' => 'SUB TOTAL', 'text' => 'x', 'value' => 76]],
                ],
                ['code' => 'columns_interpreted', 'kind' => 'columns', 'fields' => ['diameter_mm'], 'inferred' => ['diameter_mm']],
                ['code' => 'table_incomplete', 'kind' => 'tables', 'tables' => [['header_row' => 14, 'missing' => ['quantity']]]],
            ],
        ];
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode($raw, JSON_THROW_ON_ERROR)),
        ]);
        $payload = (new PythonBbsReader($runner))->parse('/tmp/reported.xlsx');

        Assert::same('inferred', $payload['columns']['diameter_mm']['match']);
        Assert::same('SUB TOTAL', $payload['skipped'][0]['label']);
        Assert::same(76, $payload['skipped'][0]['value']);
        Assert::same(['diameter_mm'], $payload['tables'][0]['inferred']);
        Assert::same([2, 2], $payload['tables'][1]['segment']);
        Assert::same(['quantity'], $payload['tables_incomplete'][0]['missing']);

        $codes = array_map(static fn (array $item): string => $item['code'], $payload['attention']);
        Assert::same(['summary_rows_skipped', 'columns_interpreted', 'table_incomplete'], $codes);
        Assert::same('SUB TOTAL', $payload['attention'][0]['details'][0]['label']);
        Assert::same(['diameter_mm'], $payload['attention'][1]['inferred']);
        Assert::same(['quantity'], $payload['attention'][2]['tables'][0]['missing']);
    },

    'a whole workbook is carried through: sheets, confidence, answers and questions' => static function (): void {
        $raw = [
            'ok' => true,
            'sheet' => [
                'index' => 0,
                'name' => 'Footings',
                'sheets_scanned' => 3,
                'sheets' => [
                    ['index' => 0, 'name' => 'Footings', 'tables' => 1, 'tables_read' => 1, 'rows' => 2, 'selected' => true],
                    ['index' => 1, 'name' => 'Beams', 'tables' => 1, 'tables_read' => 1, 'rows' => 1, 'selected' => false],
                    ['index' => 2, 'name' => 'Cover', 'tables' => 0, 'tables_read' => 0, 'rows' => 0, 'selected' => false],
                ],
            ],
            'header' => ['row_index' => 0, 'columns' => [], 'headers' => ['Bar Mark', 'Col 3', 'Qty']],
            'units' => ['length' => 'mm', 'unit' => 'mm'],
            'rows' => [],
            'columns' => [
                'diameter_mm' => [
                    'column' => 1,
                    'header' => 'Col 3',
                    'match' => 'inferred',
                    'confidence' => 'low',
                    'table_row' => 1,
                ],
                'quantity' => ['column' => 2, 'header' => 'Qty', 'match' => 'confirmed', 'confidence' => 'high'],
            ],
            'answers' => ['mapping' => ['quantity' => 2], 'dedupe' => 'drop', 'length_unit' => 'mm'],
            'tables' => [[
                'sheet_index' => 1,
                'sheet_name' => 'Beams',
                'header_row' => 2,
                'rows' => 1,
                'inferred' => [],
                'segment' => null,
                'confidence' => ['diameter_mm' => 'low', 'length_mm' => 'high'],
            ]],
            'tables_incomplete' => [
                ['sheet_name' => 'Beams', 'header_row' => 2, 'missing' => ['quantity'], 'inferred' => []],
            ],
            'skipped' => [[
                'sheet' => 'Footings',
                'sheet_index' => 0,
                'source_row' => 6,
                'reason' => 'repeat',
                'label' => 'SUB TOTAL',
                'text' => 'SUB TOTAL 76',
                'value' => 76,
            ]],
            'attention' => [[
                'code' => 'column_uncertain',
                'kind' => 'columns',
                'severity' => 'action',
                'field' => 'diameter_mm',
                'confidence' => 'low',
                'match' => 'inferred',
                'column' => 1,
                'header' => 'Col 3',
                'samples' => ['12', '16', '20'],
                'question' => 'Which column holds the bar diameter?',
                'suggested' => 1,
                'candidates' => [1, 2],
                'rivals' => ['quantity'],
                'table_row' => 1,
                'options' => [
                    ['column' => 1, 'header' => 'Col 3', 'samples' => ['12', '16', '20'], 'evidence' => 1.5, 'chosen' => true],
                    ['column' => 2, 'header' => 'Qty', 'samples' => ['8', '4'], 'evidence' => 2.1, 'chosen' => false],
                ],
            ]],
        ];
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode($raw, JSON_THROW_ON_ERROR)),
        ]);
        $payload = (new PythonBbsReader($runner))->parse('/tmp/book.xlsx', null, ['quantity' => 2], '', 'mm', 'drop');

        Assert::same('Col 3', $payload['columns']['diameter_mm']['header']);
        // The heading travels with each option: "column E or column F" is not a
        // question anybody can answer.
        Assert::same('Qty', $payload['attention'][0]['options'][1]['header']);
        Assert::same(true, $payload['attention'][0]['options'][0]['chosen']);
        Assert::same(false, $payload['attention'][0]['options'][1]['chosen']);
        Assert::same('low', $payload['columns']['diameter_mm']['confidence']);
        Assert::same(1, $payload['columns']['diameter_mm']['table_row']);
        Assert::same('confirmed', $payload['columns']['quantity']['match']);
        Assert::same('low', $payload['tables'][0]['confidence']['diameter_mm']);
        Assert::same('Beams', $payload['tables'][0]['sheet_name']);
        Assert::same(1, $payload['tables'][0]['sheet_index']);
        Assert::same('Beams', $payload['tables_incomplete'][0]['sheet_name']);
        Assert::same('Footings', $payload['skipped'][0]['sheet']);
        Assert::same('repeat', $payload['skipped'][0]['reason']);
        Assert::same(['quantity' => 2], $payload['answers']['mapping']);
        Assert::same('drop', $payload['answers']['dedupe']);
        Assert::same('mm', $payload['answers']['length_unit']);

        $sheets = $payload['sheet']['sheets'];
        Assert::same(3, count($sheets));
        Assert::same(['Footings', 'Beams', 'Cover'], array_column($sheets, 'name'));
        Assert::same([1, 1, 0], array_column($sheets, 'tables_read'));
        Assert::same([true, false, false], array_column($sheets, 'selected'));

        $question = $payload['attention'][0];
        Assert::same('Which column holds the bar diameter?', $question['question']);
        Assert::same(['12', '16', '20'], $question['samples']);
        Assert::same(1, $question['options'][0]['column']);
        Assert::same(2.1, $question['options'][1]['evidence']);
        Assert::same([1, 2], $question['candidates']);

        // The answer the operator gave is the answer Python is told about: the
        // mapping, the unit and the repeats all become argv.
        $call = $runner->lastCall();
        Assert::same(
            [
                '-m', 'optimizer.bbs', 'parse',
                '--file', '/tmp/book.xlsx', '--out', '-',
                '--length-unit', 'mm',
                '--dedupe', 'drop',
                '--map', 'quantity=2',
            ],
            $call['arguments'],
            'no --sheet: the reader chooses the worksheet itself'
        );
    },

    'a named answer keeps its value; a column question keeps its column' => static function (): void {
        $raw = [
            'ok' => true,
            'rows' => [],
            'columns' => [],
            'stats' => ['rows' => 2],
            'attention' => [
                [
                    'code' => 'table_incomplete',
                    'kind' => 'tables',
                    'severity' => 'action',
                    'tables' => [['header_row' => 7, 'missing' => ['quantity'], 'has' => ['diameter_mm']]],
                    'question' => 'Plan the rest of the schedule without it?',
                    'options' => [['value' => 'include_rest', 'label' => 'Plan the rest of the schedule', 'sample' => '']],
                ],
            ],
        ];
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode($raw, JSON_THROW_ON_ERROR)),
        ]);
        $payload = (new PythonBbsReader($runner))->parse('/tmp/half.xlsx');

        $options = $payload['attention'][0]['options'];
        Assert::same('include_rest', $options[0]['value']);
        Assert::same('Plan the rest of the schedule', $options[0]['label']);
        Assert::same(7, $payload['attention'][0]['tables'][0]['header_row']);
    },

    'the answer about an unread block becomes an argv flag and is echoed back' => static function (): void {
        $raw = [
            'ok' => true,
            'rows' => [],
            'columns' => [],
            'answers' => ['mapping' => [], 'dedupe' => null, 'length_unit' => null, 'incomplete' => 'include_rest'],
            'stats' => ['rows' => 28, 'blocks_unread' => 1],
        ];
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode($raw, JSON_THROW_ON_ERROR)),
        ]);
        $payload = (new PythonBbsReader($runner))->parse('/tmp/half.xlsx', null, [], '', null, null, 'include_rest');

        $arguments = $runner->lastCall()['arguments'];
        Assert::same(['--incomplete', 'include_rest'], array_slice($arguments, -2));
        Assert::same('include_rest', $payload['answers']['incomplete']);

        // Nothing else is passed as an answer: a typo must not become a decision.
        $runner->queue(new ProcessResult(0, json_encode($raw, JSON_THROW_ON_ERROR)));
        (new PythonBbsReader($runner))->parse('/tmp/half.xlsx', null, [], '', null, null, 'whatever');
        Assert::same(false, in_array('--incomplete', $runner->lastCall()['arguments'], true));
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

    'the reader passes the interpretation through: columns, units, notes, duplicates' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode([
                'ok' => true,
                'sheet' => ['index' => 1, 'name' => 'BBS', 'auto_selected' => true, 'sheets_scanned' => 3],
                'header' => ['row_index' => 2, 'header_rows' => [2, 3], 'columns' => ['length_mm' => 2], 'headers' => []],
                'tables' => [
                    ['header_row' => 2, 'rows' => 6, 'first_data_row' => 3, 'last_data_row' => 8],
                    ['header_row' => 12, 'rows' => 4],
                ],
                'columns' => [
                    'length_mm' => ['column' => 2, 'header' => 'Cutting Length', 'match' => 'prefix', 'unit' => 'm'],
                    'diameter_mm' => ['column' => 0, 'header' => 'Dia', 'match' => 'exact'],
                ],
                'units' => [
                    'length' => 'm',
                    'unit' => 'm',
                    'source' => 'magnitude',
                    'ambiguous' => true,
                    'header' => 'Cutting Length',
                    'candidates' => ['m', 'mm', 'furlong'],
                    'samples' => [
                        ['raw' => '2.45', 'readings' => ['mm' => 2, 'cm' => 24, 'm' => 2450]],
                        ['raw' => 3.2, 'readings' => ['m' => 3200]],
                    ],
                ],
                'duplicates' => [
                    'groups' => 1,
                    'rows' => 2,
                    'pieces' => 4,
                    'details' => [['source_rows' => [5, 6], 'diameter_mm' => 12, 'length_mm' => 2350, 'quantity' => 4]],
                ],
                'attention' => [
                    ['code' => 'length_unit_ambiguous', 'kind' => 'unit', 'samples' => 'not-an-array'],
                    ['code' => '', 'kind' => 'unit'],
                    ['code' => 'several_tables', 'kind' => 'tables', 'tables' => 2, 'rows' => 10],
                ],
                'rows' => [],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $payload = (new PythonBbsReader($runner))->parse('/tmp/x.xlsx');

        Assert::same(1, $payload['sheet']['index']);
        Assert::true($payload['sheet']['auto_selected']);
        Assert::same(3, $payload['sheet']['sheets_scanned']);
        Assert::same([2, 3], $payload['header']['header_rows']);

        Assert::same(2, count($payload['tables']));
        Assert::same(3, $payload['tables'][0]['first_data_row']);

        Assert::same('prefix', $payload['columns']['length_mm']['match']);
        Assert::same('m', $payload['columns']['length_mm']['unit']);
        Assert::same('exact', $payload['columns']['diameter_mm']['match']);
        Assert::same('', $payload['columns']['diameter_mm']['unit'], 'a diameter carries no unit');

        Assert::same('m', $payload['units']['unit']);
        Assert::same(['m', 'mm'], $payload['units']['candidates'], 'an unknown unit is dropped');
        Assert::same(2450, $payload['units']['samples'][0]['readings']['m']);
        Assert::same(0, $payload['units']['samples'][1]['readings']['mm'], 'a missing reading is zero');

        Assert::same(1, $payload['duplicates']['groups']);
        Assert::same([5, 6], $payload['duplicates']['details'][0]['source_rows']);

        Assert::same(2, count($payload['attention']), 'a note without a code is dropped');
        Assert::same('length_unit_ambiguous', $payload['attention'][0]['code']);
        Assert::same('unit', $payload['attention'][0]['kind']);
        Assert::same(2, $payload['attention'][1]['tables']);
        Assert::same(10, $payload['attention'][1]['rows']);
    },

    'a heading that names the column after a qualifier survives the pass-through' => static function (): void {
        // "Required Qty" is the quantity and "Rebar Dia." is the diameter. The
        // reader says so with match "contains"; the field is validated against a
        // list of matches, and a value missing from that list is silently turned
        // into "assumed" — which turns a heading the reader understood into a
        // column it had to guess at.
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode([
                'ok' => true,
                'sheet' => ['index' => 0, 'name' => 'Workshop Register'],
                'columns' => [
                    'quantity' => ['column' => 3, 'header' => 'Required Qty', 'match' => 'contains', 'confidence' => 'high'],
                    'diameter_mm' => ['column' => 1, 'header' => 'Rebar Dia.', 'match' => 'contains', 'confidence' => 'high'],
                ],
                'rows' => [],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $payload = (new PythonBbsReader($runner))->parse('/tmp/x.xlsx');

        Assert::same('contains', $payload['columns']['quantity']['match']);
        Assert::same('contains', $payload['columns']['diameter_mm']['match']);
        Assert::same('Required Qty', $payload['columns']['quantity']['header']);
    },

    'a missing column comes back with the columns that were found' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(2, json_encode([
                'ok' => false,
                'error' => [
                    'code' => 'missing_columns',
                    'message' => 'could not find these columns: quantity; map them by hand',
                    'detail' => [
                        'missing' => ['quantity'],
                        'found' => ['diameter_mm' => ['column' => 0, 'header' => 'Dia']],
                        'header' => ['row_index' => 2],
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $thrown = Assert::throws(static fn () => (new PythonBbsReader($runner))->parse('/tmp/x.xlsx'));

        Assert::same('E2002', $thrown->errorCode);
        Assert::same(['quantity'], $thrown->context['missing']);
        Assert::same('Dia', $thrown->context['found']['diameter_mm']['header']);
        Assert::same('missing_columns', $thrown->context['reader_code']);
    },

    'the sheet is only named on the command line when one was chosen' => static function (): void {
        $payload = json_encode(['ok' => true, 'rows' => []], JSON_THROW_ON_ERROR);

        $runner = new \Tests\Support\FakeRunner([new ProcessResult(0, $payload)]);
        (new PythonBbsReader($runner))->parse('/tmp/x.xlsx');
        Assert::false(
            in_array('--sheet', $runner->lastCall()['arguments'], true),
            'no sheet flag means the reader chooses'
        );
        Assert::false(in_array('--length-unit', $runner->lastCall()['arguments'], true));

        $runner2 = new \Tests\Support\FakeRunner([new ProcessResult(0, $payload)]);
        (new PythonBbsReader($runner2))->parse('/tmp/x.xlsx', 2, [], '', 'cm');
        $arguments = $runner2->lastCall()['arguments'];
        Assert::same('2', $arguments[array_search('--sheet', $arguments, true) + 1]);
        Assert::same('cm', $arguments[array_search('--length-unit', $arguments, true) + 1]);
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
        Assert::contains('did not return usable JSON', $thrown->detail);
    },

    'a reader that prints nothing is named as such, not as broken JSON' => static function (): void {
        // This is what a deleted `if __name__ == "__main__"` looks like from PHP:
        // the module imports, does nothing, exits 0 and prints no bytes.
        foreach (['', "\n"] as $empty) {
            $runner = new \Tests\Support\FakeRunner([new ProcessResult(0, $empty)]);
            $thrown = Assert::throws(static fn () => (new PythonBbsReader($runner))->inspect('/tmp/x.xlsx'));
            Assert::same('E1003', $thrown->errorCode);
            Assert::contains('printed nothing', $thrown->detail);
            Assert::contains('python -m optimizer.bbs', $thrown->detail);
        }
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

    'a misspelt heading survives the pass-through as fuzzy, not as a guess' => static function (): void {
        // "Daimeter" is a heading with one letter out of place. The reader reads
        // it; a whitelist that does not know the word turns a heading the sheet
        // stated into a column the reader had to guess at, which is a different
        // claim about the operator's own file.
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode([
                'ok' => true,
                'columns' => [
                    'diameter_mm' => ['column' => 1, 'header' => 'Daimeter', 'match' => 'fuzzy', 'confidence' => 'high'],
                    'quantity' => ['column' => 3, 'header' => 'Quanity', 'match' => 'fuzzy', 'confidence' => 'high'],
                ],
                'rows' => [],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $payload = (new PythonBbsReader($runner))->parse('/tmp/x.xlsx');

        Assert::same('fuzzy', $payload['columns']['diameter_mm']['match']);
        Assert::same('fuzzy', $payload['columns']['quantity']['match']);
        Assert::same('Daimeter', $payload['columns']['diameter_mm']['header']);
    },

    'a match word nobody defined is not shown as a match' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode([
                'ok' => true,
                'columns' => ['quantity' => ['column' => 3, 'header' => 'Qty', 'match' => 'psychic']],
                'rows' => [],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $payload = (new PythonBbsReader($runner))->parse('/tmp/x.xlsx');

        Assert::same('assumed', $payload['columns']['quantity']['match']);
    },

    'the sheet\'s own totals travel with the payload, three states and all' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode([
                'ok' => true,
                'rows' => [],
                'totals' => [
                    'agree' => false,
                    'checked' => 3,
                    'figures' => [
                        ['source_row' => 15, 'label' => 'SUB TOTAL', 'value' => 76, 'diameter_mm' => 12,
                         'state' => 'agree', 'unit' => 'pcs', 'read' => 76.0, 'expected_pieces' => 76],
                        ['source_row' => 18, 'label' => 'GRAND TOTAL', 'value' => 104, 'diameter_mm' => null,
                         'state' => 'disagree', 'unit' => 'pcs', 'read' => 28.0, 'expected_pieces' => 28],
                        ['source_row' => 19, 'label' => 'TOTAL WEIGHT', 'value' => 284.3, 'diameter_mm' => null,
                         'state' => 'learn'],
                    ],
                    'mismatches' => [],
                ],
                'stats' => ['totals_agree' => false, 'totals_checked' => 3],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $payload = (new PythonBbsReader($runner))->parse('/tmp/x.xlsx');

        Assert::same(false, $payload['totals']['agree']);
        Assert::same(3, $payload['totals']['checked']);
        Assert::same('disagree', $payload['totals']['figures'][1]['state']);
        Assert::same(104.0, $payload['totals']['figures'][1]['value']);
        Assert::same(28.0, $payload['totals']['figures'][1]['read']);
        // An unknown state is not a warning: it becomes "unchecked".
        Assert::same('unchecked', $payload['totals']['figures'][2]['state']);
        Assert::same(false, $payload['stats']['totals_agree']);
        Assert::same(3, $payload['stats']['totals_checked']);
        Assert::same(1, count($payload['totals']['mismatches']));
    },

    'the totals note keeps its count and its figures through the pass-through' => static function (): void {
        // The note says "3 totals checked against the sheet". That sentence is only
        // true if `checked` and `figures` survive the sanitiser — a whitelist that
        // drops them leaves the note claiming a check it cannot show, and a screen
        // that says "0 totals checked … they add up".
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode([
                'ok' => true,
                'rows' => [],
                'attention' => [[
                    'kind' => 'totals',
                    'code' => 'totals_agree',
                    'severity' => 'info',
                    'checked' => 3,
                    'figures' => [
                        ['source_row' => 15, 'label' => 'SUB TOTAL', 'value' => 76, 'read' => 76.0,
                         'diameter_mm' => 12, 'state' => 'agree', 'unit' => 'pieces'],
                        ['source_row' => 16, 'label' => 'SUB TOTAL', 'value' => 28, 'read' => 28.0,
                         'diameter_mm' => 16, 'state' => 'agree', 'unit' => 'pieces'],
                        ['source_row' => 18, 'label' => 'GRAND TOTAL', 'value' => 104, 'read' => 104.0,
                         'diameter_mm' => null, 'state' => 'agree', 'unit' => 'pieces'],
                    ],
                ]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $payload = (new PythonBbsReader($runner))->parse('/tmp/x.xlsx');
        $note = $payload['attention'][0];

        Assert::same(3, $note['checked']);
        Assert::same(3, count($note['figures']));
        Assert::same('SUB TOTAL', $note['figures'][0]['label']);
        Assert::same(76.0, $note['figures'][0]['read']);
        Assert::same(12, $note['figures'][0]['diameter_mm']);
        Assert::same('agree', $note['figures'][0]['state']);
    },

    'a payload with no totals reports nothing checked rather than agreeing' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode(['ok' => true, 'rows' => []], JSON_THROW_ON_ERROR)),
        ]);

        $payload = (new PythonBbsReader($runner))->parse('/tmp/x.xlsx');

        Assert::same(null, $payload['totals']['agree']);
        Assert::same(0, $payload['totals']['checked']);
        Assert::same(null, $payload['stats']['totals_agree']);
    },

    'worksheet rows and scoped totals survive the reader sanitiser' => static function (): void {
        $figure = [
            'sheet_index' => 1,
            'sheet' => 'Annex',
            'source_row' => 84,
            'label' => 'TOTAL',
            'value' => 10,
            'read' => 10.0,
            'diameter_mm' => null,
            'state' => 'agree',
            'unit' => 'pieces',
            'expected_pieces' => 10,
            'expected_length_mm' => 12700,
            'scope' => 'sheet',
            'table_header_row' => null,
        ];
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode([
                'ok' => true,
                'sheet' => ['index' => 0, 'name' => 'Register'],
                'rows' => [[
                    'sheet_index' => 1,
                    'sheet_name' => 'Annex',
                    'source_row' => 3,
                    'bar_mark' => 'QA-02',
                    'diameter_mm' => 20,
                    'length_mm' => 3450,
                    'quantity' => null,
                    'problems' => [[
                        'source_row' => 3,
                        'sheet_index' => 1,
                        'sheet_name' => 'Annex',
                        'source' => 'reader',
                        'field' => 'quantity',
                        'code' => 'not_a_number',
                        'value' => 'N/A',
                    ]],
                ]],
                'totals' => ['agree' => true, 'checked' => 1, 'figures' => [$figure]],
                'attention' => [[
                    'kind' => 'totals',
                    'code' => 'totals_agree',
                    'checked' => 1,
                    'flagged_rows' => 1,
                    'unread_blocks' => 0,
                    'figures' => [$figure],
                ]],
                'tables_incomplete' => [[
                    'sheet_index' => 1,
                    'sheet_name' => 'Annex',
                    'header_row' => 90,
                    'missing' => ['quantity'],
                    'inferred' => [],
                ]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $payload = (new PythonBbsReader($runner))->parse('/tmp/mixed.xlsx');
        Assert::same('Annex', $payload['rows'][0]['sheet_name']);
        Assert::same(1, $payload['rows'][0]['sheet_index']);
        Assert::same('reader', $payload['rows'][0]['problems'][0]['source']);
        Assert::same('Annex', $payload['rows'][0]['problems'][0]['sheet_name']);
        Assert::same(3, $payload['rows'][0]['problems'][0]['source_row']);
        Assert::same('sheet', $payload['totals']['figures'][0]['scope']);
        Assert::same(12700, $payload['totals']['figures'][0]['expected_length_mm']);
        Assert::same('Annex', $payload['attention'][0]['figures'][0]['sheet']);
        Assert::same(1, $payload['attention'][0]['flagged_rows']);
        Assert::same(1, $payload['tables_incomplete'][0]['sheet_index']);
        Assert::same('Annex', $payload['tables_incomplete'][0]['sheet_name']);
        Assert::same(90, $payload['tables_incomplete'][0]['header_row']);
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
