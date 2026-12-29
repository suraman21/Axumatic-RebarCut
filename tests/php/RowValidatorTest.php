<?php

declare(strict_types=1);

use App\Import\ImportException;
use App\Import\RowValidator;
use Tests\Assert;

require_once __DIR__ . '/Support/Fakes.php';

use function Tests\Support\fixture;

return [
    'the real footing schedule is accepted row for row' => static function (): void {
        $preview = (new RowValidator())->review(fixture('parsed.json'));

        Assert::same(8, count($preview->rows));
        Assert::same([], $preview->flaggedRows());
        Assert::same(104, $preview->importablePieces());
        Assert::same(261180, $preview->importableLengthMm());
        Assert::same('Reinforcement Schedule', $preview->sheet['name'] ?? null);
        Assert::same('mm', $preview->units['length']);

        $byDiameter = $preview->byDiameter();
        Assert::same(2, count($byDiameter));
        Assert::same(12, $byDiameter[0]['diameter_mm']);
        Assert::same(76, $byDiameter[0]['pieces']);
        Assert::same(16, $byDiameter[1]['diameter_mm']);
        Assert::same(28, $byDiameter[1]['pieces']);
    },

    'reader problems become readable row messages' => static function (): void {
        $payload = [
            'sheet' => ['index' => 0, 'name' => 'S1'],
            'header' => ['row_index' => 0, 'columns' => []],
            'units' => ['length' => 'mm'],
            'rows' => [[
                'source_row' => 7,
                'diameter_mm' => null,
                'length_mm' => null,
                'quantity' => null,
                'grade' => 'B500BWR',
                'raw' => ['Dia (mm)' => 'twelve'],
                'problems' => [
                    ['field' => 'diameter_mm', 'code' => 'not_a_number', 'value' => 'twelve'],
                    ['field' => 'length_mm', 'code' => 'empty', 'value' => ''],
                    ['field' => 'made_up_field', 'code' => 'whatever', 'value' => 'x'],
                ],
            ]],
        ];

        $preview = (new RowValidator())->review($payload);
        $row = $preview->rows[0];

        Assert::false($row->isValid());
        Assert::same(7, $row->sourceRow);
        Assert::same(2, count($row->problems), 'unknown fields are dropped');
        Assert::same('Diameter is not a number ("twelve")', $row->problems[0]['message']);
        Assert::same('Cutting length is empty', $row->problems[1]['message']);
        Assert::same(0, $preview->importablePieces());
        Assert::same('flagged', $preview->rows[0]->toArray()['status']);
    },

    'values outside the configured ranges are refused, not stored' => static function (): void {
        $row = static fn (?int $dia, ?int $len, ?int $qty): array => [
            'source_row' => 2,
            'diameter_mm' => $dia,
            'length_mm' => $len,
            'quantity' => $qty,
            'problems' => [],
        ];
        $payload = [
            'sheet' => [], 'header' => [], 'units' => [],
            'rows' => [
                $row(13, 2350, 4),        // not a stock diameter
                $row(12, 40, 4),          // too short to be a bar
                $row(12, 25001, 4),       // longer than any stock bar
                $row(12, 2350, 0),        // no pieces
                $row(12, 2350, 5000),     // absurd quantity
                $row(12, 2350, 4),        // fine
            ],
        ];

        $preview = (new RowValidator())->review($payload);
        $messages = array_map(
            static fn ($flagged): string => $flagged->problems[0]['message'],
            $preview->flaggedRows()
        );

        Assert::same(5, count($preview->flaggedRows()));
        Assert::same(1, count($preview->importableRows()));
        Assert::same(4, $preview->importablePieces());
        Assert::contains('Ø13 mm is not a stock bar size', $messages[0]);
        Assert::contains('outside 100–25 000 mm', $messages[1]);
        Assert::contains('outside 1–1 000', $messages[4]);
    },

    'a custom diameter allowlist is respected' => static function (): void {
        $payload = [
            'sheet' => [], 'header' => [], 'units' => [],
            'rows' => [[
                'source_row' => 2, 'diameter_mm' => 13, 'length_mm' => 1000, 'quantity' => 1, 'problems' => [],
            ]],
        ];

        // Ø13 is not a stock size by default…
        Assert::same(1, count((new RowValidator())->review($payload)->flaggedRows()));
        // …but a workshop that does stock it can say so.
        Assert::same(0, count((new RowValidator(20_000, [12, 13]))->review($payload)->flaggedRows()));
    },

    'strings are sanitised before they leave the importer' => static function (): void {
        $payload = [
            'sheet' => [], 'header' => [], 'units' => [],
            'rows' => [[
                'source_row' => 2,
                'bar_mark' => str_repeat('A', 100) . "\x00",
                'member_ref' => ' F1 ',
                'diameter_mm' => 12,
                'length_mm' => 2350,
                'quantity' => 4,
                'grade' => 'B500BWR',
                'spacing_mm' => 0,
                'notes' => "line\nbreak",
                'raw' => ['Dia' => 12, 5 => 'numeric key'],
                'problems' => [],
            ]],
        ];

        $row = (new RowValidator())->review($payload)->rows[0];
        Assert::same(64, strlen($row->barMark), 'bar mark capped at 64 bytes');
        Assert::same('F1', $row->memberRef);
        Assert::null($row->spacingMm, 'zero spacing is not a spacing');
        Assert::same(['Dia' => '12'], $row->raw, 'non-string keys are dropped');
    },

    'a payload that is not a row list is refused' => static function (): void {
        $thrown = Assert::throws(
            static fn () => (new RowValidator())->review(['rows' => 'nope']),
            'expected an ImportException'
        );
        Assert::same(ImportException::class, $thrown::class);
        Assert::same('E1003', $thrown->errorCode);
    },

    'too many rows hits the row cap' => static function (): void {
        $payload = ['rows' => array_fill(0, 3, ['source_row' => 1, 'problems' => []])];
        $thrown = Assert::throws(
            static fn () => (new RowValidator(2))->review($payload),
            'expected a row-cap exception'
        );
        Assert::same('E1002', $thrown->errorCode);
    },

    'the verdict workbook reports 104 pieces and asks nothing' => static function (): void {
        $payload = fixture('parsed.json');
        $payload['skipped'] = [
            ['source_row' => 7, 'label' => 'SUB TOTAL', 'text' => 'SUB TOTAL 76', 'value' => 76],
            ['source_row' => 12, 'label' => 'GRAND TOTAL', 'text' => 'GRAND TOTAL 104', 'value' => 104],
        ];
        $payload['columns'] = [
            'diameter_mm' => ['column' => 0, 'header' => 'Item', 'match' => 'inferred'],
            'length_mm' => ['column' => 2, 'header' => 'Cutting Length', 'match' => 'exact'],
            'quantity' => ['column' => 3, 'header' => 'Remarks', 'match' => 'inferred'],
        ];
        $payload['attention'] = [
            [
                'code' => 'summary_rows_skipped',
                'kind' => 'skipped',
                'severity' => 'info',
                'rows' => 2,
                'details' => $payload['skipped'],
            ],
            [
                'code' => 'columns_interpreted',
                'kind' => 'columns',
                'severity' => 'info',
                'fields' => ['diameter_mm', 'quantity'],
                'inferred' => ['diameter_mm', 'quantity'],
            ],
        ];

        $preview = (new RowValidator())->review($payload);
        $array = $preview->toArray();

        Assert::same(104, $preview->importablePieces());
        Assert::same(261180, $preview->importableLengthMm());
        Assert::same(2, $array['summary']['skipped']);
        Assert::same('SUB TOTAL', $array['skipped'][0]['label']);
        Assert::same(0, $array['summary']['needs_attention'], 'explaining a reading is not asking a question');

        $codes = array_map(static fn (array $note): string => $note['code'], $array['notes']);
        Assert::same(['summary_rows_skipped', 'columns_interpreted'], $codes);
        Assert::contains('SUB TOTAL', $array['notes'][0]['title'] . $array['notes'][0]['detail']);
        Assert::same('Columns read from the values', $array['notes'][1]['title']);
        Assert::contains('bar diameters', $array['notes'][1]['detail']);

        $diameter = null;
        foreach ($array['fields'] as $field) {
            if ($field['field'] === 'diameter_mm') {
                $diameter = $field;
            }
        }
        Assert::same('interpreted', $diameter['state']);
        Assert::same('Read from the values, not the heading “Item”', $diameter['note']);
    },

    'a table with no quantity column is named, not silently dropped' => static function (): void {
        $payload = fixture('parsed.json');
        $payload['tables_incomplete'] = [
            ['header_row' => 14, 'missing' => ['quantity'], 'inferred' => []],
        ];
        $payload['attention'] = [[
            'code' => 'table_incomplete',
            'kind' => 'tables',
            'severity' => 'action',
            'tables' => $payload['tables_incomplete'],
        ]];

        $preview = (new RowValidator())->review($payload);
        $array = $preview->toArray();

        Assert::same(1, $array['summary']['needs_attention']);
        Assert::same('table_incomplete', $array['notes'][0]['code']);
        Assert::same('check', $array['notes'][0]['state']);
        Assert::contains('row 14', $array['notes'][0]['detail']);
        Assert::contains('quantity', $array['notes'][0]['detail']);
        Assert::same(104, $preview->importablePieces(), 'the complete table is still imported');
    },

    'row labels identify the spreadsheet line' => static function (): void {
        $row = (new RowValidator())->review(fixture('parsed.json'))->rows[0];
        Assert::contains('F1', $row->label());
        Assert::contains('Ø12', $row->label());
        Assert::contains('row 4', $row->label());
    },
];
