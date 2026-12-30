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

    'the messy workshop register imports whole and asks nothing' => static function (): void {
        // The operator's own messy file (tests/fixtures/bbs/messy-import-test.xlsx),
        // read by the real Python reader and saved verbatim. Two blocks that word
        // their headings differently, three units of length, counts written with
        // their unit in the text, subtotals, a grand total and five legend lines —
        // and still nothing to answer: 104 pieces over 261.18 m, Ø12 76 / Ø16 28.
        $preview = (new RowValidator())->review(fixture('messy-parsed.json'));

        Assert::same(4, count($preview->rows));
        Assert::same([], $preview->flaggedRows());
        Assert::same(104, $preview->importablePieces());
        Assert::same(261180, $preview->importableLengthMm());
        Assert::same(null, $preview->openQuestion());
        Assert::same(0, $preview->summary()['blocks_unread']);
        Assert::same('Workshop Register', $preview->sheet['name'] ?? null);
        // The sheet's own arithmetic came with it: three totals (Ø12 76, Ø16 28,
        // 104 all diameters) and every one of them agrees with the rows read.
        Assert::same(true, $preview->summary()['totals_agree']);
        Assert::same(null, $preview->summary()['totals_expected']);
        Assert::same(3, count($preview->toArray()['totals']['figures']));

        $byDiameter = $preview->byDiameter();
        Assert::same([12, 76, 185800], [$byDiameter[0]['diameter_mm'], $byDiameter[0]['pieces'], $byDiameter[0]['total_length_mm']]);
        Assert::same([16, 28, 75380], [$byDiameter[1]['diameter_mm'], $byDiameter[1]['pieces'], $byDiameter[1]['total_length_mm']]);

        $byCode = [];
        foreach ($preview->toArray()['notes'] as $note) {
            $byCode[$note['code']] = $note;
        }
        Assert::contains('2 tables found', $byCode['several_tables']['title']);
        Assert::contains('3 summary rows skipped', $byCode['summary_rows_skipped']['title']);
        Assert::contains('5 note lines skipped', $byCode['note_rows_skipped']['title']);
        Assert::contains('and 1 more', $byCode['note_rows_skipped']['detail']);
        // The headings named the columns; the reader saw past the extra words.
        Assert::same('Columns understood from their headings', $byCode['columns_interpreted']['title']);
        Assert::contains('“Required Qty” → quantity', $byCode['columns_interpreted']['detail']);
        Assert::false(str_contains($byCode['columns_interpreted']['detail'], 'read from the values'));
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

    'reader and validator failures explain their cause and remedy with the worksheet' => static function (): void {
        $payload = [
            'sheet' => ['index' => 1, 'name' => 'Annex'],
            'rows' => [
                [
                    'source_row' => 3,
                    'diameter_mm' => 20,
                    'length_mm' => null,
                    'quantity' => 2,
                    'problems' => [[
                        'field' => 'length_mm', 'code' => 'too_large', 'value' => '10070000',
                        'source' => 'reader',
                    ]],
                ],
                [
                    'source_row' => 4,
                    'diameter_mm' => 13,
                    'length_mm' => 2350,
                    'quantity' => 4,
                    'problems' => [],
                ],
            ],
        ];
        $preview = (new RowValidator())->review($payload);
        $reader = $preview->rows[0];
        Assert::same('Annex', $reader->sheetName);
        Assert::same(1, $reader->sheetIndex);
        Assert::same('reader', $reader->problems[0]['source']);
        Assert::contains('workbook reader', $reader->problems[0]['cause']);
        Assert::contains('unit', $reader->problems[0]['remedy']);
        Assert::same(3, $reader->problems[0]['source_row']);
        Assert::same('Annex', $reader->problems[0]['sheet_name']);

        $validator = $preview->rows[1];
        Assert::same('validator', $validator->problems[0]['source']);
        Assert::contains('application validator', $validator->problems[0]['cause']);
        Assert::contains('row stays out of the plan', $validator->problems[0]['remedy']);
        Assert::contains('sheet “Annex”', $validator->label());
        Assert::contains('row 4', $validator->label());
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

    'a block with no quantity column is a question, because leaving it out is a decision' => static function (): void {
        $payload = fixture('parsed.json');
        $payload['tables_incomplete'] = [
            ['header_row' => 14, 'missing' => ['quantity'], 'has' => ['diameter_mm', 'length_mm'], 'inferred' => []],
        ];
        $payload['attention'] = [[
            'code' => 'table_incomplete',
            'kind' => 'tables',
            'severity' => 'action',
            'tables' => $payload['tables_incomplete'],
            'question' => 'Nothing can be planned from a block that could not be read. '
                . 'Plan the rest of the schedule without it?',
            'options' => [['value' => 'include_rest', 'label' => 'Plan the rest of the schedule']],
        ]];

        $preview = (new RowValidator())->review($payload);
        $array = $preview->toArray();
        $note = $array['notes'][0];

        Assert::same('table_incomplete', $note['code']);
        // Blocking: a plan that covers 28 of 104 pieces must not be able to say
        // "confirmed" without the operator knowing.
        Assert::same('check', $note['state']);
        Assert::notNull($preview->openQuestion());
        Assert::same('include_rest', $note['options'][0]['value']);
        Assert::contains('row 14', $note['detail']);
        Assert::contains('quantity', $note['detail']);
        Assert::contains('diameter, cutting length', $note['detail']);
        Assert::same(104, $preview->importablePieces(), 'the complete table is still imported');

        // Answered, the same payload is a warning: the plan may go ahead and the
        // record says it covers part of the workbook.
        $payload['attention'][0]['severity'] = 'warn';
        $payload['attention'][0]['question'] = '';
        $answered = (new RowValidator())->review($payload);
        Assert::same('warn', $answered->toArray()['notes'][0]['state']);
        Assert::null($answered->openQuestion());
        Assert::same(1, $answered->summary()['blocks_unread']);
    },

    'a contested column is a question with the columns as answers' => static function (): void {
        $payload = fixture('parsed.json');
        $payload['columns']['diameter_mm']['confidence'] = 'low';
        $payload['attention'] = [[
            'code' => 'column_conflict',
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
            'options' => [
                ['column' => 1, 'header' => 'Col 3', 'samples' => ['12', '16', '20'], 'chosen' => true],
                ['column' => 2, 'header' => 'Col 2', 'samples' => ['16', '20', '12'], 'chosen' => false],
            ],
            'rivals' => ['quantity'],
            'table_row' => 1,
        ]];

        $preview = (new RowValidator())->review($payload);
        $array = $preview->toArray();
        $question = $preview->openQuestion();

        Assert::notNull($question, 'an unsure column must stop the plan');
        Assert::same('column_conflict', $question['code']);
        Assert::same('columns', $question['kind']);
        Assert::same('low', $question['confidence']);
        Assert::same(1, $array['summary']['needs_attention']);
        Assert::same('check', $array['notes'][0]['state']);
        Assert::contains('Col 3', $array['notes'][0]['detail']);
        Assert::contains('bar diameters', $array['notes'][0]['detail']);
        Assert::contains('could also be a quantity', $array['notes'][0]['detail']);
        Assert::same('Which column holds the bar diameter?', $array['notes'][0]['question']);
        // The answers are the columns, labelled with their headings and values.
        Assert::same('1', $array['notes'][0]['options'][0]['value']);
        Assert::contains('Col 3', $array['notes'][0]['options'][0]['label']);
        Assert::contains('12, 16, 20', $array['notes'][0]['options'][0]['sample']);
        Assert::same('2', $array['notes'][0]['options'][1]['value']);
        // The rows still import; it is the plan that waits for the answer.
        Assert::same(104, $preview->importablePieces());
    },

    'the same bars on two worksheets are a question, not a decision' => static function (): void {
        $payload = fixture('parsed.json');
        $payload['attention'] = [[
            'code' => 'duplicate_across_sheets',
            'kind' => 'sheets',
            'severity' => 'action',
            'rows' => 2,
            'pieces' => 12,
            'sheets' => ['Footings', 'Summary'],
            'details' => [[
                'member_ref' => 'F1',
                'bar_mark' => 'A1',
                'diameter_mm' => 12,
                'length_mm' => 2350,
                'quantity' => 8,
                'sheets' => ['Footings', 'Summary'],
                'source_rows' => [4, 4],
            ]],
        ]];

        $preview = (new RowValidator())->review($payload);
        $array = $preview->toArray();
        $note = $array['notes'][0];

        Assert::same('check', $note['state']);
        Assert::same('sheets', $note['kind']);
        Assert::contains('“Footings” and “Summary”', $note['detail']);
        Assert::contains('Ø12 2 350 mm × 8', $note['detail']);
        Assert::same('drop', $note['suggested']);
        Assert::same(['drop', 'keep'], array_column($note['options'], 'value'));
        Assert::same('duplicate_across_sheets', $preview->openQuestion()['code'] ?? null);
    },

    'rows with a missing value are out of the plan and said so' => static function (): void {
        $payload = fixture('parsed.json');
        $lost = (int) $payload['rows'][0]['quantity'];
        $payload['rows'][0]['quantity'] = null;
        $payload['rows'][0]['problems'] = [[
            'source_row' => 4,
            'field' => 'quantity',
            'problem' => 'empty',
            'value' => '',
            'message' => 'The quantity is missing.',
        ]];
        $payload['attention'] = [[
            'code' => 'rows_need_attention',
            'kind' => 'rows',
            'severity' => 'action',
            'rows' => 1,
            'pieces' => 0,
        ]];

        $preview = (new RowValidator())->review($payload);
        $array = $preview->toArray();

        // No question: the row is simply not planned, which is the whole point.
        Assert::same(null, $preview->openQuestion());
        Assert::same('warn', $array['notes'][0]['state']);
        Assert::same(1, count($preview->flaggedRows()));
        Assert::same(104 - $lost, $preview->importablePieces(), 'the flagged row is not counted');
        Assert::same(104 - $lost, $array['summary']['pieces']);
    },

    'a heading the reader knows is not blamed for a doubt about its values' => static function (): void {
        $payload = fixture('parsed.json');
        $payload['columns']['diameter_mm']['confidence'] = 'medium';
        $payload['attention'] = [[
            'code' => 'column_uncertain',
            'kind' => 'columns',
            'severity' => 'action',
            'field' => 'diameter_mm',
            'confidence' => 'medium',
            'match' => 'exact',
            'heading_known' => true,
            'column' => 1,
            'header' => 'Bar dia',
            'samples' => ['150 c/c', '200 c/c'],
            'question' => 'Which column holds the bar diameter?',
            'suggested' => 1,
            'options' => [
                ['column' => 1, 'header' => 'Bar dia', 'samples' => ['150 c/c', '200 c/c'], 'chosen' => true],
            ],
        ]];

        $note = (new RowValidator())->review($payload)->toArray()['notes'][0];

        // The heading is right; the values are what made the reader doubt it.
        Assert::contains('The heading “Bar dia” says this is the diameter', $note['detail']);
        Assert::contains('do not all agree with it', $note['detail']);
        Assert::same(false, str_contains($note['detail'], 'does not say what the column is'));
    },

    'a heading the reader did not know is said to be unknown, not wrong' => static function (): void {
        $payload = fixture('parsed.json');
        $payload['columns']['diameter_mm']['confidence'] = 'low';
        $payload['attention'] = [[
            'code' => 'column_uncertain',
            'kind' => 'columns',
            'severity' => 'action',
            'field' => 'diameter_mm',
            'confidence' => 'low',
            'match' => 'inferred',
            'heading_known' => false,
            'column' => 1,
            'header' => 'Bar dia',
            'samples' => ['16 mm', 'D-16'],
            'question' => 'Which column holds the bar diameter?',
            'suggested' => 1,
            'options' => [
                ['column' => 1, 'header' => 'Bar dia', 'samples' => ['16 mm', 'D-16'], 'chosen' => true],
            ],
        ]];

        $note = (new RowValidator())->review($payload)->toArray()['notes'][0];

        Assert::contains('is not a name the reader knew', $note['detail']);
        Assert::contains('16 mm, D-16', $note['detail']);
        // And the answer offered is the heading the operator sees, not "column B".
        Assert::contains('Bar dia', $note['options'][0]['label']);
    },

    'the legend lines a sheet prints inside its table are named, not asked about' => static function (): void {
        $payload = fixture('parsed.json');
        $payload['skipped'] = [
            ['sheet_index' => 0, 'sheet' => 'BBS', 'source_row' => 16, 'reason' => 'note',
             'label' => '1) Lengths are not all in the same unit.', 'text' => '1) Lengths are not all in the same unit.'], 
            ['sheet_index' => 0, 'sheet' => 'BBS', 'source_row' => 17, 'reason' => 'note',
             'label' => '2) Quantities may contain text such as "pcs".', 'text' => '2) Quantities may contain text such as "pcs".'],
            ['sheet_index' => 0, 'sheet' => 'BBS', 'source_row' => 12, 'reason' => 'summary',
             'label' => 'SUB TOTAL', 'text' => 'SUB TOTAL 104', 'value' => 104],
        ];
        $payload['attention'] = [
            [
                'code' => 'summary_rows_skipped',
                'kind' => 'skipped',
                'severity' => 'info',
                'rows' => 1,
                'details' => [$payload['skipped'][2]],
            ],
            [
                'code' => 'note_rows_skipped',
                'kind' => 'skipped',
                'severity' => 'info',
                'rows' => 2,
                'details' => [$payload['skipped'][0], $payload['skipped'][1]],
            ],
        ];

        $preview = (new RowValidator())->review($payload);
        $array = $preview->toArray();
        $note = $array['notes'][1];

        Assert::same('note_rows_skipped', $note['code']);
        Assert::same('ok', $note['state']);
        Assert::contains('2 note lines skipped', $note['title']);
        Assert::contains('Lengths are not all in the same unit', $note['detail']);
        Assert::contains('(row 16)', $note['detail']);
        Assert::contains('commentary, not bars', $note['detail']);
        // Notes never hold a plan: the rows are still importable.
        Assert::same(null, $preview->openQuestion() === null ? null : $preview->openQuestion()['code']);
        Assert::same(104, $preview->importablePieces());
    },

    'a heading completed from the block above is announced, not hidden' => static function (): void {
        $payload = fixture('parsed.json');
        $payload['columns'] = [
            'diameter_mm' => ['column' => 3, 'header' => 'Dia (mm)', 'match' => 'exact', 'confidence' => 'high', 'unit' => ''],
            'length_mm' => ['column' => 6, 'header' => 'Cutting Length (mm)', 'match' => 'prefix', 'confidence' => 'high', 'unit' => 'mm'],
            'quantity' => ['column' => 3, 'header' => 'Qty', 'match' => 'assumed', 'confidence' => 'high', 'unit' => ''],
        ];
        $payload['attention'] = [[
            'code' => 'columns_borrowed',
            'kind' => 'columns',
            'severity' => 'info',
            'fields' => ['quantity'],
            'rows' => 1,
            'borrowed' => [[
                'field' => 'quantity',
                'column' => 3,
                'header' => 'Qty',
                'header_row' => 8,
                'from_row' => 4,
                'samples' => ['16', '12'],
            ]],
        ]];

        $array = (new RowValidator())->review($payload)->toArray();
        $note = $array['notes'][0];

        Assert::same('ok', $note['state']);
        Assert::contains('Qty', $note['detail']);
        Assert::contains('heading row 4', $note['detail']);
        // The chip says where the heading came from.
        $quantity = null;
        foreach ($array['fields'] as $field) {
            if ($field['field'] === 'quantity') {
                $quantity = $field;
            }
        }
        Assert::notNull($quantity);
        Assert::contains('completed from the block above', $quantity['note']);
    },

    'a column question offers headings and values, not letters' => static function (): void {
        $payload = fixture('parsed.json');
        $payload['attention'] = [[
            'code' => 'column_conflict',
            'kind' => 'columns',
            'severity' => 'action',
            'field' => 'diameter_mm',
            'confidence' => 'low',
            'match' => 'inferred',
            'column' => 4,
            'header' => 'X',
            'samples' => ['16', '12'],
            'rivals' => ['quantity'],
            'question' => 'Which column holds the bar diameter?',
            'suggested' => 4,
            'options' => [
                ['column' => 4, 'header' => 'X', 'chosen' => true, 'samples' => ['16', '12'], 'evidence' => 1.5],
                ['column' => 5, 'header' => 'Y', 'chosen' => false, 'samples' => ['16', '12'], 'evidence' => 1.5],
            ],
        ]];

        $note = (new RowValidator())->review($payload)->toArray()['notes'][0];

        Assert::same('“X”', $note['options'][0]['label']);
        Assert::same('“Y”', $note['options'][1]['label']);
        Assert::same('16, 12', $note['options'][1]['sample']);
        // Both are named in the sentence, so the choice can be made from the note
        // alone.
        Assert::contains('“X” or “Y” (16, 12) would do', $note['detail']);
        Assert::same('check', $note['state']);
    },

    'row labels identify the spreadsheet line' => static function (): void {
        $row = (new RowValidator())->review(fixture('parsed.json'))->rows[0];
        Assert::contains('F1', $row->label());
        Assert::contains('Ø12', $row->label());
        Assert::contains('row 4', $row->label());
    },
];
