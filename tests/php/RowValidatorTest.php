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

    'row labels identify the spreadsheet line' => static function (): void {
        $row = (new RowValidator())->review(fixture('parsed.json'))->rows[0];
        Assert::contains('F1', $row->label());
        Assert::contains('Ø12', $row->label());
        Assert::contains('row 4', $row->label());
    },
];
