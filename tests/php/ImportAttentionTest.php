<?php

declare(strict_types=1);

use App\Import\ImportAttention;
use App\Import\ImportPreview;
use App\Import\RowValidator;
use Tests\Assert;

/**
 * The words the preview uses when the reader is not certain.
 *
 * The reader emits codes only (`length_unit_ambiguous`, `duplicate_rows`);
 * everything an engineer reads is written here, so these tests are the copy.
 */
return [
    'a unit question is asked with the numbers that make it matter' => static function (): void {
        $units = [
            'unit' => 'm',
            'source' => 'magnitude',
            'ambiguous' => true,
            'header' => 'Cutting Length',
            'samples' => [[
                'raw' => '2.45',
                'readings' => ['mm' => 2, 'cm' => 24, 'm' => 2450],
            ]],
        ];
        $notes = ImportAttention::notes(
            [['code' => 'length_unit_ambiguous', 'kind' => 'unit']],
            ['length_mm' => ['column' => 2, 'header' => 'Cutting Length', 'match' => 'exact', 'unit' => 'm']],
            $units,
        );

        Assert::same(1, count($notes));
        $note = $notes[0];
        Assert::same('length_unit_ambiguous', $note['code']);
        Assert::same('check', $note['state']);
        Assert::same('length_mm', $note['field']);
        Assert::same('Check the cutting-length unit', $note['title']);
        Assert::same('Which unit is 2.45 in?', $note['question']);
        Assert::same('m', $note['suggested']);
        Assert::contains('“Cutting Length” does not name a unit', $note['detail']);

        Assert::same(['m', 'mm', 'cm'], array_column($note['options'], 'unit'));
        Assert::same('2.45 m = 2 450 mm', $note['options'][0]['sample']);
        Assert::same('2.45 mm = 2 mm', $note['options'][1]['sample']);
        Assert::same('2.45 cm = 24 mm', $note['options'][2]['sample']);
    },

    'a duplicated line is described and kept' => static function (): void {
        $notes = ImportAttention::notes(
            [[
                'code' => 'duplicate_rows',
                'kind' => 'duplicate',
                'rows' => 2,
                'pieces' => 4,
                'details' => [[
                    'source_rows' => [5, 6],
                    'diameter_mm' => 12,
                    'length_mm' => 2350,
                    'quantity' => 4,
                    'member_ref' => 'F1',
                    'bar_mark' => 'A1',
                ]],
            ]],
            [],
            [],
        );

        Assert::same('2 rows look duplicated', $notes[0]['title']);
        Assert::contains('Rows 5 and 6 say the same thing', $notes[0]['detail']);
        Assert::contains('Ø12 × 2 350 mm × 4 pieces', $notes[0]['detail']);
        Assert::contains('kept in the plan', $notes[0]['detail']);
        Assert::same('duplicate', $notes[0]['kind']);
    },

    'attention copy covers rows, tables and interpreted headings' => static function (): void {
        $columns = [
            'diameter_mm' => ['column' => 0, 'header' => 'Size', 'match' => 'prefix', 'unit' => ''],
            'quantity' => ['column' => 2, 'header' => 'Count', 'match' => 'prefix', 'unit' => ''],
        ];
        $notes = ImportAttention::notes(
            [
                ['code' => 'rows_need_attention', 'kind' => 'rows', 'rows' => 2, 'pieces' => 3],
                ['code' => 'several_tables', 'kind' => 'tables', 'tables' => 2, 'rows' => 44],
                ['code' => 'columns_interpreted', 'kind' => 'columns', 'fields' => ['diameter_mm', 'quantity']],
                ['code' => 'something_unknown', 'kind' => 'other'],
            ],
            $columns,
            [],
        );

        Assert::same(3, count($notes), 'an unknown code is dropped, not shown raw');
        Assert::same('2 rows need attention', $notes[0]['title']);
        Assert::same('ok', $notes[1]['state']);
        Assert::same('2 tables found on this worksheet', $notes[1]['title']);
        Assert::contains('44 rows were read from all of them', $notes[1]['detail']);
        Assert::same('Columns understood from their headings', $notes[2]['title']);
        Assert::contains('“Size” → diameter', $notes[2]['detail']);
        Assert::contains('“Count” → quantity', $notes[2]['detail']);
    },

    'a heading that names the column after a qualifier is a name, not a guess' => static function (): void {
        // The reader understands "Required Qty" as the quantity — the sheet named
        // the column, it just put a word in front of it. Telling the operator the
        // heading "is not a name the reader knew" would blame their sheet for a
        // doubt of ours.
        $columns = [
            'quantity' => ['column' => 3, 'header' => 'Required Qty', 'match' => 'contains', 'unit' => ''],
        ];
        $notes = ImportAttention::notes(
            [[
                'code' => 'column_uncertain',
                'kind' => 'columns',
                'field' => 'quantity',
                'column' => 3,
                'header' => 'Required Qty',
                'match' => 'contains',
                'samples' => ['64'],
            ]],
            $columns,
            [],
        );

        Assert::same('Check the quantity column', $notes[0]['title']);
        Assert::contains('The heading “Required Qty” says this is the quantity', $notes[0]['detail']);
        Assert::false(
            str_contains($notes[0]['detail'], 'not a name the reader knew'),
            'a qualifier is not ignorance'
        );
    },

    'every field reports its own state, including the ones the file lacks' => static function (): void {
        $columns = [
            'member_ref' => ['column' => 0, 'header' => 'Footing ID', 'match' => 'exact', 'unit' => ''],
            'diameter_mm' => ['column' => 1, 'header' => 'Dia (mm)', 'match' => 'exact', 'unit' => ''],
            'length_mm' => ['column' => 2, 'header' => 'Cutting Length', 'match' => 'exact', 'unit' => 'm'],
            'quantity' => ['column' => 3, 'header' => 'Count', 'match' => 'prefix', 'unit' => ''],
        ];
        $notes = ImportAttention::notes(
            [['code' => 'length_unit_ambiguous', 'kind' => 'unit']],
            $columns,
            [
                'unit' => 'm',
                'ambiguous' => true,
                'samples' => [['raw' => '2.45', 'readings' => ['mm' => 2, 'cm' => 24, 'm' => 2450]]],
                'header' => 'Cutting Length',
            ],
        );
        $fields = ImportAttention::fields($columns, ['unit' => 'm'], $notes);

        Assert::same(
            ['member_ref', 'bar_mark', 'diameter_mm', 'length_mm', 'quantity', 'spacing_mm', 'grade', 'notes'],
            array_column($fields, 'field'),
            'the eight fields, in the order a schedule is read'
        );
        $byField = [];
        foreach ($fields as $field) {
            $byField[$field['field']] = $field;
        }

        Assert::same('Member / footing ID', $byField['member_ref']['label']);
        Assert::same('confirmed', $byField['member_ref']['state']);
        Assert::same('confirmed', $byField['diameter_mm']['state']);
        Assert::same('interpreted', $byField['quantity']['state']);
        Assert::contains('understood as quantity', $byField['quantity']['note']);
        Assert::same('check', $byField['length_mm']['state']);
        Assert::same('Which unit is 2.45 in?', $byField['length_mm']['note']);
        Assert::same('m', $byField['length_mm']['unit']);
        Assert::same('missing', $byField['bar_mark']['state']);
        Assert::same('Not in this file', $byField['bar_mark']['note']);
    },

    'the preview carries the interpretation into the API payload' => static function (): void {
        $payload = [
            'sheet' => ['index' => 1, 'name' => 'BBS', 'auto_selected' => true, 'sheets_scanned' => 3],
            'header' => ['row_index' => 2, 'header_rows' => [2], 'columns' => ['length_mm' => 2]],
            'units' => [
                'length' => 'm',
                'unit' => 'm',
                'source' => 'magnitude',
                'ambiguous' => true,
                'samples' => [['raw' => '2.45', 'readings' => ['mm' => 2, 'cm' => 24, 'm' => 2450]]],
                'header' => 'Cutting Length',
            ],
            'columns' => [
                'length_mm' => ['column' => 2, 'header' => 'Cutting Length', 'match' => 'exact', 'unit' => 'm'],
            ],
            'tables' => [['header_row' => 2, 'rows' => 1, 'first_data_row' => 3, 'last_data_row' => 3]],
            'duplicates' => ['groups' => 1, 'rows' => 2, 'pieces' => 4, 'details' => []],
            'attention' => [
                ['code' => 'length_unit_ambiguous', 'kind' => 'unit'],
                ['code' => 'duplicate_rows', 'kind' => 'duplicate', 'rows' => 2, 'pieces' => 4],
            ],
            'rows' => [[
                'source_row' => 3,
                'bar_mark' => 'A1',
                'member_ref' => 'F1',
                'diameter_mm' => 12,
                'length_mm' => 2450,
                'quantity' => 4,
                'grade' => '',
                'spacing_mm' => null,
                'notes' => '',
                'raw' => [],
                'problems' => [],
            ]],
        ];

        $preview = (new RowValidator())->review($payload);
        $array = $preview->toArray();

        Assert::same(['fields', 'notes', 'duplicates', 'tables'], array_values(array_intersect(
            ['fields', 'notes', 'duplicates', 'tables'],
            array_keys($array)
        )));
        Assert::same('length_unit_ambiguous', $array['notes'][0]['code']);
        Assert::same('check', $array['notes'][0]['state']);
        Assert::same('length_unit_ambiguous', $array['summary']['open_question']['code']);
        Assert::same(2, $array['summary']['needs_attention']);
        Assert::same(1, count($array['tables']));
        Assert::same('m', $array['units']['unit']);
        Assert::true($array['units']['ambiguous']);
        Assert::same('m', $array['fields'][3]['unit']);

        // A preview with nothing to ask says so.
        $clean = ImportPreview::from(
            ['index' => 0, 'name' => 'BBS'],
            ['row_index' => 2, 'columns' => [], 'headers' => []],
            ['length' => 'mm', 'unit' => 'mm'],
            $preview->rows,
            [],
            [],
        );
        Assert::null($clean->toArray()['summary']['open_question']);
        Assert::same(0, $clean->toArray()['summary']['needs_attention']);
    },

    'the sheet\'s own total, when it agrees, is said once and quietly' => static function (): void {
        $notes = ImportAttention::notes([
            ['kind' => 'totals', 'code' => 'totals_agree', 'severity' => 'info', 'checked' => 3, 'figures' => [
                ['label' => 'SUB TOTAL', 'value' => 76, 'diameter_mm' => 12, 'state' => 'agree', 'source_row' => 15],
                ['label' => 'SUB TOTAL', 'value' => 28, 'diameter_mm' => 16, 'state' => 'agree', 'source_row' => 16],
                ['label' => 'GRAND TOTAL', 'value' => 104, 'diameter_mm' => null, 'state' => 'agree', 'source_row' => 18],
            ]],
        ], [], []);

        Assert::same('totals_agree', $notes[0]['code']);
        Assert::same('ok', $notes[0]['state']);
        Assert::same('3 totals checked against the sheet', $notes[0]['title']);
        Assert::same(
            'The rows in this import add up to the totals the sheet prints: 76 pieces of Ø12, '
            . '28 pieces of Ø16, 104 pieces. Nothing was dropped on the way in.',
            $notes[0]['detail']
        );
    },

    'a totals note with no count claims nothing' => static function (): void {
        // What the screen showed when the figures were dropped: "0 totals checked
        // against the sheet — the rows add up". A note may only claim what it can
        // show, so with nothing checked it says exactly that and nothing more.
        $notes = ImportAttention::notes([
            ['kind' => 'totals', 'code' => 'totals_agree', 'severity' => 'info', 'checked' => 0, 'figures' => []],
        ], [], []);

        Assert::same('No total on this sheet could be checked', $notes[0]['title']);
        Assert::same('ok', $notes[0]['state']);
        Assert::contains('nothing was verified beyond the rows themselves', $notes[0]['detail']);
        Assert::false(str_contains($notes[0]['detail'], 'add up to'));
    },

    'a total that does not add up puts both numbers in front of the operator' => static function (): void {
        // The one defect a row-by-row review cannot see: no row is wrong, a row is
        // missing. The note carries both sides of the comparison, because "the
        // totals do not match" without the numbers is a puzzle, not a warning.
        $notes = ImportAttention::notes([
            ['kind' => 'totals', 'code' => 'totals_disagree', 'severity' => 'warn', 'figures' => [
                ['label' => 'GRAND TOTAL', 'value' => 104, 'read' => 28.0, 'source_row' => 18,
                 'diameter_mm' => null, 'state' => 'disagree'],
            ]],
        ], [], []);

        Assert::same('totals_disagree', $notes[0]['code']);
        Assert::same('totals', $notes[0]['kind']);
        // A warning, not a question: the plan is still built, and says what it
        // covers. A 'check' here would refuse every plan over a total the
        // operator cannot change.
        Assert::same('warn', $notes[0]['state']);
        Assert::same('The sheet\'s own total does not match this import', $notes[0]['title']);
        Assert::contains('GRAND TOTAL (row 18) says 104 pieces, this import holds 28 pieces.', $notes[0]['detail']);
        Assert::contains('check the workbook before ordering steel', $notes[0]['detail']);
    },

    'totals name their worksheet and do not hide flagged or unread rows' => static function (): void {
        $notes = ImportAttention::notes([
            ['kind' => 'totals', 'code' => 'totals_agree', 'severity' => 'info', 'checked' => 1,
             'flagged_rows' => 1, 'unread_blocks' => 1, 'figures' => [
                 ['label' => 'TOTAL', 'value' => 10, 'read' => 10, 'sheet' => 'Annex',
                  'source_row' => 84, 'state' => 'agree'],
             ]],
            ['kind' => 'totals', 'code' => 'totals_disagree', 'severity' => 'warn', 'figures' => [
                ['label' => 'TOTAL', 'value' => 10, 'read' => 9, 'sheet' => 'Annex',
                 'source_row' => 84, 'state' => 'disagree'],
            ]],
        ], [], []);

        Assert::contains('flagged row is listed separately', $notes[0]['detail']);
        Assert::contains('unread block is also listed separately', $notes[0]['detail']);
        Assert::contains('TOTAL on sheet “Annex” (row 84)', $notes[1]['detail']);
    },

    'a misspelt heading is described as misspelt, not as a guess at the values' => static function (): void {
        $notes = ImportAttention::notes([
            ['kind' => 'columns', 'code' => 'columns_interpreted', 'severity' => 'info',
             'fields' => ['diameter_mm'], 'inferred' => []],
        ], [
            'diameter_mm' => ['column' => 1, 'header' => 'Daimeter', 'match' => 'fuzzy', 'confidence' => 'high'],
        ], []);

        Assert::same('Misspelt headings understood', $notes[0]['title']);
        Assert::same(['diameter_mm'], $notes[0]['misspelt']);
        Assert::contains('“Daimeter” was read as the diameter', $notes[0]['detail']);
        Assert::contains('a letter or two from the name', $notes[0]['detail']);
    },

    'a fuzzy heading column that needs a decision says which way it read the word' => static function (): void {
        $notes = ImportAttention::notes([
            ['kind' => 'columns', 'code' => 'column_conflict', 'field' => 'diameter_mm', 'column' => 1,
             'header' => 'Daimeter', 'match' => 'fuzzy', 'confidence' => 'low',
             'samples' => ['12', '16'], 'rivals' => ['quantity'], 'options' => []],
        ], ['diameter_mm' => ['column' => 1, 'header' => 'Daimeter', 'match' => 'fuzzy']], []);

        Assert::contains('is a letter or two from the diameter', $notes[0]['detail']);
        Assert::contains('could also be a quantity', $notes[0]['detail']);
    },

    'an inferred length column explains the values and names a usable column action' => static function (): void {
        $notes = ImportAttention::notes([
            ['kind' => 'columns', 'code' => 'column_uncertain', 'field' => 'length_mm', 'column' => 3,
             'header' => '7,410', 'match' => 'inferred', 'confidence' => 'low',
             'samples' => ['7,740', '2,980', '3,085'], 'options' => []],
        ], [], []);

        Assert::same('Which column holds the cutting length?', $notes[0]['question']);
        Assert::contains('values in column D', $notes[0]['detail']);
        Assert::contains('“7,410” is a sheet value, not a confirmed column name', $notes[0]['detail']);
        Assert::contains('Choose the column that contains the cutting length below', $notes[0]['detail']);
        Assert::same(false, str_contains($notes[0]['detail'], 'heading “7,410”'));
        Assert::same('3', $notes[0]['options'][0]['value']);
    },
];
