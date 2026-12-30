<?php

declare(strict_types=1);

namespace App\Import;

/**
 * The sentences for "this import needs a decision".
 *
 * The reader reports machine codes (`length_unit_ambiguous`, `duplicate_rows`,
 * …) because it must stay language-free; this class turns them into the one
 * question the preview actually asks, in the operator's own words. Nothing here
 * blocks the import: every note is shown inline in the preview, and only the
 * unit question has to be answered before the plan is built.
 */
final class ImportAttention
{
    /** Copy for the eight schedule fields, in the order a BBS is read. */
    public const FIELD_LABELS = [
        'member_ref' => 'Member / footing ID',
        'bar_mark' => 'Bar mark',
        'diameter_mm' => 'Diameter',
        'length_mm' => 'Cutting length',
        'quantity' => 'Quantity',
        'spacing_mm' => 'Spacing',
        'grade' => 'Grade',
        'notes' => 'Notes / direction',
    ];

    private const UNIT_LABEL = ['mm' => 'millimetres', 'cm' => 'centimetres', 'm' => 'metres'];

    /** How many skipped rows one sentence can name before it stops reading. */
    private const LISTED = 4;

    /** What a column's cells look like, when the heading did not say. */
    private const VALUE_NOUNS = [
        'diameter_mm' => 'bar diameters',
        'length_mm' => 'cutting lengths',
        'quantity' => 'counts of bars',
    ];

    /**
     * @param list<array<string,mixed>> $items reader attention items
     * @param array<string,array<string,mixed>> $columns field => detected column
     * @param array<string,mixed> $units
     * @return list<array<string,mixed>>
     */
    public static function notes(array $items, array $columns, array $units): array
    {
        $notes = [];
        foreach ($items as $item) {
            $note = self::note($item, $columns, $units);
            if ($note !== null) {
                $notes[] = $note;
            }
        }
        return $notes;
    }

    /**
     * Per-field status for the preview chips: what was found, and whether the
     * operator has to look at it.
     *
     * @param array<string,array<string,mixed>> $columns
     * @param array<string,mixed> $units
     * @param list<array<string,mixed>> $notes
     * @return list<array{field:string,label:string,header:string,state:string,note:string,unit:string}>
     */
    public static function fields(array $columns, array $units, array $notes): array
    {
        $checking = [];
        $borrowed = [];
        foreach ($notes as $note) {
            if (($note['state'] ?? '') === 'check' && isset($note['field'])) {
                $checking[(string) $note['field']] = (string) ($note['question'] ?? $note['detail'] ?? '');
            }
            if (($note['code'] ?? '') === 'columns_borrowed') {
                foreach (is_array($note['borrowed'] ?? null) ? $note['borrowed'] : [] as $entry) {
                    if (is_array($entry) && isset($entry['field'])) {
                        $borrowed[(string) $entry['field']] = $entry;
                    }
                }
            }
        }

        $fields = [];
        foreach (self::FIELD_LABELS as $field => $label) {
            $column = $columns[$field] ?? null;
            $state = 'missing';
            $note = 'Not in this file';
            $unit = '';
            if (is_array($column)) {
                $state = 'confirmed';
                $note = 'Read from “' . (string) ($column['header'] ?? '') . '”';
                if (($column['match'] ?? 'exact') === 'confirmed') {
                    $state = 'confirmed';
                    $note = 'You confirmed “' . (string) ($column['header'] ?? '') . '” as the '
                        . strtolower($label);
                } elseif (($column['match'] ?? 'exact') === 'inferred') {
                    $state = 'interpreted';
                    $note = 'Read from the values, not the heading “' . (string) ($column['header'] ?? '') . '”';
                } elseif (($column['match'] ?? 'exact') !== 'exact') {
                    $state = 'interpreted';
                    $note = '“' . (string) ($column['header'] ?? '') . '” understood as ' . strtolower($label);
                }
                if (isset($borrowed[$field])) {
                    $state = 'interpreted';
                    $note = '“' . (string) ($borrowed[$field]['header'] ?? '')
                        . '” completed from the block above (heading row '
                        . (int) ($borrowed[$field]['from_row'] ?? 0) . ')';
                }
                if ($field === 'length_mm' || $field === 'spacing_mm') {
                    $unit = (string) ($column['unit'] ?? '');
                }
                // How sure the reader is, kept separate from what it did about
                // it: a confirmed column is still worth a confidence chip.
                $confidence = (string) ($column['confidence'] ?? 'high');
            }
            $confidence = $confidence ?? 'high';
            if (isset($checking[$field])) {
                $state = 'check';
                $note = $checking[$field];
            }
            $fields[] = [
                'field' => $field,
                'label' => $label,
                'header' => is_array($column) ? (string) ($column['header'] ?? '') : '',
                'state' => $state,
                'confidence' => $confidence,
                'note' => $note,
                'unit' => $field === 'length_mm' ? (string) ($units['unit'] ?? $unit) : $unit,
            ];
        }
        return $fields;
    }

    /**
     * One note: a heading, one sentence of evidence, and — where it exists — the
     * question and its answers.
     *
     * @param array<string,mixed> $item
     * @param array<string,array<string,mixed>> $columns
     * @param array<string,mixed> $units
     * @return array<string,mixed>|null
     */
    private static function note(array $item, array $columns, array $units): ?array
    {
        return match ((string) ($item['code'] ?? '')) {
            'length_unit_ambiguous' => self::unitNote($units),
            'duplicate_rows' => self::duplicateNote($item),
            'rows_need_attention' => [
                'code' => 'rows_need_attention',
                'kind' => 'rows',
                'state' => 'warn',
                'title' => self::plural((int) ($item['rows'] ?? 0), 'row needs', 'rows need') . ' attention',
                'detail' => 'They stay in the preview with the reason against them, and they are '
                    . 'left out of the plan until they are fixed.',
                'rows' => (int) ($item['rows'] ?? 0),
            ],
            'several_tables' => [
                'code' => 'several_tables',
                'kind' => 'tables',
                'title' => self::plural((int) ($item['tables'] ?? 0), 'table', 'tables')
                    . ((int) ($item['sheets'] ?? 1) > 1 ? ' found in this workbook' : ' found on this worksheet'),
                'detail' => self::plural((int) ($item['rows'] ?? 0), 'row', 'rows')
                    . ' were read from all of them'
                    . ((int) ($item['sheets'] ?? 1) > 1
                        ? ' (across ' . self::plural((int) $item['sheets'], 'worksheet', 'worksheets') . ')'
                        : '')
                    . ' — a schedule is often split by structure.',
                'state' => 'ok',
            ],
            'columns_interpreted' => self::interpretedNote($item, $columns),
            'summary_rows_skipped' => self::skippedNote($item),
            'table_incomplete' => self::incompleteNote($item),
            'column_uncertain' => self::columnNote($item),
            'column_conflict' => self::columnNote($item),
            'note_rows_skipped' => self::noteRowsNote($item),
            'columns_borrowed' => self::borrowedNote($item),
            'totals_agree' => self::totalsNote($item),
            'totals_disagree' => self::totalsNote($item),
            'duplicate_across_sheets' => self::sheetRepeatNote($item),
            'repeats_kept' => self::sheetRepeatNote($item),
            default => null,
        };
    }

    /**
     * The one question that must be answered: what does a bare "2.45" mean?
     *
     * @param array<string,mixed> $units
     * @return array<string,mixed>
     */
    private static function unitNote(array $units): array
    {
        $chosen = (string) ($units['unit'] ?? 'mm');
        $header = (string) ($units['header'] ?? '');
        $samples = is_array($units['samples'] ?? null) ? $units['samples'] : [];
        $first = is_array($samples[0] ?? null) ? $samples[0] : null;
        $readings = is_array($first['readings'] ?? null) ? $first['readings'] : [];
        $raw = $first === null ? '' : (string) ($first['raw'] ?? '');

        $options = [];
        foreach (['m', 'mm', 'cm'] as $unit) {
            $mm = (int) ($readings[$unit] ?? 0);
            $options[] = [
                'value' => $unit,
                'unit' => $unit,
                'label' => self::UNIT_LABEL[$unit],
                'sample' => $raw === '' ? '' : $raw . ' ' . $unit . ' = ' . self::mm($mm),
            ];
        }

        $detail = $header === ''
            ? 'The cutting lengths are plain numbers and the heading does not name a unit.'
            : 'The heading “' . $header . '” does not name a unit, and the values are plain numbers.';
        if ((bool) ($units['mixed'] ?? false)) {
            $detail = 'Some cells carry their own unit and some do not; the bare ones were read as '
                . self::UNIT_LABEL[$chosen] . '.';
        }

        return [
            'code' => 'length_unit_ambiguous',
            'kind' => 'unit',
            'state' => 'check',
            'field' => 'length_mm',
            'title' => 'Check the cutting-length unit',
            'detail' => $detail,
            'question' => $raw === ''
                ? 'Which unit are the cutting lengths in?'
                : 'Which unit is ' . $raw . ' in?',
            'suggested' => $chosen,
            'options' => $options,
        ];
    }

    /**
     * A repeated line is reported, never removed: it may be a second pour or a
     * copy-paste accident, and only the engineer can tell.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private static function duplicateNote(array $item): array
    {
        $details = is_array($item['details'] ?? null) ? $item['details'] : [];
        $first = is_array($details[0] ?? null) ? $details[0] : null;
        $detail = 'They are kept in the plan. Remove one only if it is a copy-paste repeat.';
        if ($first !== null) {
            $rows = array_map('intval', is_array($first['source_rows'] ?? null) ? $first['source_rows'] : []);
            $bits = [];
            if ((int) ($first['diameter_mm'] ?? 0) > 0) {
                $bits[] = 'Ø' . (int) $first['diameter_mm'];
            }
            if ((int) ($first['length_mm'] ?? 0) > 0) {
                $bits[] = self::mm((int) $first['length_mm']);
            }
            if ((int) ($first['quantity'] ?? 0) > 0) {
                $bits[] = self::plural((int) $first['quantity'], 'piece', 'pieces');
            }
            if ($rows !== []) {
                $detail = 'Rows ' . implode(' and ', $rows) . ' say the same thing'
                    . ($bits === [] ? '' : ' (' . implode(' × ', $bits) . ')')
                    . '. ' . $detail;
            }
        }

        return [
            'code' => 'duplicate_rows',
            'kind' => 'duplicate',
            'title' => self::plural((int) ($item['rows'] ?? 0), 'row looks', 'rows look') . ' duplicated',
            'detail' => $detail,
            'rows' => (int) ($item['rows'] ?? 0),
            'pieces' => (int) ($item['pieces'] ?? 0),
        ];
    }

    /**
     * @param array<string,mixed> $item
     * @param array<string,array<string,mixed>> $columns
     * @return array<string,mixed>
     */
    private static function interpretedNote(array $item, array $columns): array
    {
        $inferred = array_map(
            'strval',
            is_array($item['inferred'] ?? null) ? $item['inferred'] : []
        );
        $bits = [];
        $misspelt = [];
        foreach (is_array($item['fields'] ?? null) ? $item['fields'] : [] as $field) {
            $field = (string) $field;
            $label = strtolower(self::FIELD_LABELS[$field] ?? $field);
            $column = $columns[$field] ?? null;
            if (!is_array($column)) {
                continue;
            }
            $header = (string) ($column['header'] ?? '');
            $match = (string) ($column['match'] ?? 'inferred');
            if (in_array($field, $inferred, true)) {
                $bits[] = 'the ' . $label . ' came from the column headed “' . $header
                    . '”, because its values are ' . (self::VALUE_NOUNS[$field] ?? $label);
            } elseif ($match === 'fuzzy') {
                // The reader understood a misspelt heading. Saying so is better
                // than silently correcting the operator's own sheet.
                $bits[] = '“' . $header . '” was read as the ' . $label
                    . ', because it is a letter or two from the name and its values agree';
                $misspelt[] = $field;
            } else {
                $bits[] = '“' . $header . '” → ' . $label;
            }
        }

        return [
            'code' => 'columns_interpreted',
            'kind' => 'columns',
            'state' => 'ok',
            'title' => $misspelt !== []
                ? 'Misspelt headings understood'
                : ($inferred === []
                    ? 'Columns understood from their headings'
                    : 'Columns read from the values'),
            'detail' => $bits === []
                ? 'Some headings were not spelled the usual way.'
                : ($inferred === []
                    ? 'These headings name the columns, with words around the name the '
                        . 'reader had to see past: '
                    : 'The heading did not say what the column is, so the values were read instead: ')
                    . implode('; ', $bits) . '.',
            'inferred' => $inferred,
            'misspelt' => $misspelt,
        ];
    }

    /**
     * The sheet's own total, checked against the rows that were read.
     *
     * This is the one check a row-by-row review can never make: a block that was
     * never read produces no bad row, only a missing one. When the arithmetic
     * agrees the operator is told once, quietly; when it does not, the numbers on
     * both sides are put in front of them, because that is the whole warning.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private static function totalsNote(array $item): array
    {
        $figures = is_array($item['figures'] ?? null) ? $item['figures'] : [];
        $disagree = ($item['code'] ?? '') === 'totals_disagree';

        if (!$disagree) {
            $checked = (int) ($item['checked'] ?? count($figures));
            if ($checked <= 0) {
                // Nothing was compared, so nothing is claimed. This is what a note
                // looks like when its figures were dropped on the way to the screen —
                // and "0 totals checked against the sheet … they add up" is a
                // sentence that says the opposite of what it knows.
                return [
                    'code' => 'totals_agree',
                    'kind' => 'totals',
                    'state' => 'ok',
                    'title' => 'No total on this sheet could be checked',
                    'detail' => 'The sheet prints no subtotals this reader can compare with the rows, '
                        . 'so nothing was verified beyond the rows themselves.',
                    'figures' => [],
                ];
            }
            $sheetNames = array_values(array_unique(array_filter(array_map(
                static fn ($figure): string => is_array($figure) ? (string) ($figure['sheet'] ?? '') : '',
                $figures
            ))));
            $flagged = (int) ($item['flagged_rows'] ?? 0);
            $unread = (int) ($item['unread_blocks'] ?? 0);
            $title = self::plural($checked, 'total checked', 'totals checked')
                . (count($sheetNames) > 1 ? ' against their worksheets' : ' against the sheet');
            if ($flagged > 0 || $unread > 0) {
                $detail = 'The readable rows add up to the '
                    . ($checked === 1 ? 'total' : 'totals') . ' the sheet prints'
                    . self::figures($figures) . '. ';
                if ($flagged > 0) {
                    $detail .= self::plural($flagged, 'flagged row is', 'flagged rows are')
                        . ' listed separately and left out of this comparison';
                }
                if ($unread > 0) {
                    $detail .= ($flagged > 0 ? '; ' : '') . self::plural(
                        $unread,
                        'unread block is',
                        'unread blocks are'
                    ) . ' also listed separately';
                }
                $detail .= '.';
            } else {
                $detail = 'The rows in this import add up to the '
                    . ($checked === 1 ? 'total' : 'totals') . ' the sheet prints'
                    . self::figures($figures) . '. Nothing was dropped on the way in.';
            }
            return [
                'code' => 'totals_agree',
                'kind' => 'totals',
                'state' => 'ok',
                'title' => $title,
                'detail' => $detail,
                'figures' => $figures,
                'flagged_rows' => $flagged,
                'unread_blocks' => $unread,
            ];
        }

        $bits = [];
        foreach (array_slice($figures, 0, 4) as $figure) {
            if (!is_array($figure)) {
                continue;
            }
            $label = trim((string) ($figure['label'] ?? 'TOTAL'));
            $claimed = (float) ($figure['value'] ?? 0);
            $read = (float) ($figure['read'] ?? 0);
            $row = (int) ($figure['source_row'] ?? 0);
            $sheet = trim((string) ($figure['sheet'] ?? ''));
            $location = $label === '' ? 'The sheet' : $label;
            if ($sheet !== '') {
                $location .= ' on sheet “' . $sheet . '”';
            }
            if ($row > 0) {
                $location .= ' (row ' . $row . ')';
            }
            $bits[] = $location . ' says ' . self::tally($claimed) . ', this import holds ' . self::tally($read);
        }

        return [
            'code' => 'totals_disagree',
            // A warning, never a question: there is nothing to answer here — the
            // rows that were read are the rows there are. Blocking the plan on a
            // total nobody can change would leave the operator with no next step,
            // which is worse than a plan that says what it covers.
            'kind' => 'totals',
            'state' => 'warn',
            'title' => 'The sheet\'s own total does not match this import',
            'detail' => ($bits === [] ? 'The totals on the sheet do not add up to the rows that were read.' : implode('; ', $bits) . '.')
                . ' A block of the schedule was probably not read: the plan and the purchase list '
                . 'cover only the rows here, so check the workbook before ordering steel.',
            'figures' => $figures,
            'flagged_rows' => (int) ($item['flagged_rows'] ?? 0),
            'unread_blocks' => (int) ($item['unread_blocks'] ?? 0),
        ];
    }

    /**
     * "76 pieces", "261 m" — the reading on the right-hand side of a comparison.
     *
     * @param array<int,array<string,mixed>> $figures
     */
    private static function figures(array $figures): string
    {
        $bits = [];
        foreach (array_slice($figures, 0, 3) as $figure) {
            if (!is_array($figure)) {
                continue;
            }
            $value = (float) ($figure['value'] ?? 0);
            if ($value <= 0) {
                continue;
            }
            $bits[] = self::tally($value) . ((string) ($figure['diameter_mm'] ?? '') !== ''
                ? ' of Ø' . (int) $figure['diameter_mm']
                : '');
        }

        return $bits === [] ? '' : ': ' . implode(', ', $bits);
    }

    private static function tally(float $value): string
    {
        $rounded = round($value, 2);
        $whole = (int) round($rounded);
        if (abs($rounded - $whole) < 0.005) {
            return self::plural($whole, 'piece', 'pieces');
        }

        return rtrim(rtrim(number_format($rounded, 2, '.', ''), '0'), '.');
    }

    /**
     * Subtotal rows are the sheet's own arithmetic. They are skipped, and said to
     * be skipped — never reported as unreadable rows.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private static function skippedNote(array $item): array
    {
        $details = is_array($item['details'] ?? null) ? $item['details'] : [];
        $bits = [];
        foreach (array_slice($details, 0, 6) as $detail) {
            if (!is_array($detail)) {
                continue;
            }
            $label = trim((string) ($detail['label'] ?? ''));
            if ($label === '') {
                continue;
            }
            $row = (int) ($detail['source_row'] ?? 0);
            $value = $detail['value'] ?? null;
            $bits[] = $label . ($row > 0 ? ' (row ' . $row . ')' : '')
                . (is_numeric($value) ? ': ' . self::count((int) $value) : '');
        }

        $rows = (int) ($item['rows'] ?? count($details));

        return [
            'code' => 'summary_rows_skipped',
            'kind' => 'skipped',
            'state' => 'ok',
            'title' => self::plural($rows, 'summary row', 'summary rows') . ' skipped',
            'detail' => ($bits === []
                ? 'The sheet totals its own rows.'
                : implode('; ', $bits) . '.')
                . ($rows === 1
                    ? ' It is the sheet\'s own arithmetic, not a bar, so it is left out of the import —'
                        . ' the plan is recalculated from the rows themselves.'
                    : ' They are the sheet\'s own arithmetic, not bars, so they are left out of the import —'
                        . ' the plan is recalculated from the rows themselves.'),
            'rows' => $rows,
            'details' => array_slice($details, 0, 10),
        ];
    }

    /**
     * A table on the sheet that could not be read on its own headings — a block
     * with no quantity column, say. It is named, not silently dropped.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private static function incompleteNote(array $item): array
    {
        $tables = is_array($item['tables'] ?? null) ? $item['tables'] : [];
        $bits = [];
        foreach (array_slice($tables, 0, 4) as $table) {
            if (!is_array($table)) {
                continue;
            }
            $missing = array_map(
                static fn ($field): string => strtolower(self::FIELD_LABELS[(string) $field] ?? (string) $field),
                is_array($table['missing'] ?? null) ? $table['missing'] : []
            );
            $has = array_map(
                static fn ($field): string => strtolower(self::FIELD_LABELS[(string) $field] ?? (string) $field),
                is_array($table['has'] ?? null) ? $table['has'] : []
            );
            $row = (int) ($table['header_row'] ?? 0);
            $bits[] = 'the block starting on row ' . $row
                . ($missing === [] ? '' : ' has no ' . implode(' or ', $missing) . ' column')
                . ($has === [] ? '' : ' (it has ' . implode(', ', $has) . ')');
        }

        // Asked, not warned about. A block that could not be read is left out of
        // the plan, and a plan that quietly covers 28 of a workbook's 104 pieces
        // still says "optimal" — so the operator is the one who decides it may be
        // left out, and the answer travels with the plan.
        $question = (string) ($item['question'] ?? '');
        $options = [];
        foreach (is_array($item['options'] ?? null) ? $item['options'] : [] as $option) {
            if (!is_array($option) || ($option['value'] ?? '') !== 'include_rest') {
                continue;
            }
            $options[] = [
                'value' => 'include_rest',
                'label' => (string) ($option['label'] ?? 'Plan the rest of the schedule'),
                'sample' => '',
            ];
        }

        return [
            'code' => 'table_incomplete',
            'kind' => 'tables',
            'state' => $question === '' ? 'warn' : 'check',
            'title' => self::plural(count($tables), 'block', 'blocks') . ' could not be read',
            'detail' => ($bits === [] ? 'A block on this sheet is missing a column.' : ucfirst(implode('; ', $bits)) . '.')
                . ($question === ''
                    ? ' The complete tables on the sheet were imported, as you asked.'
                    : ' Nothing from it is in the plan, and nothing is guessed at it.'),
            'question' => $question,
            'options' => $options,
            'tables' => array_slice($tables, 0, 10),
        ];
    }

    /**
     * "Is "Col 3" the diameter?" — the question that stops a guess from becoming
     * steel. Options are the columns that would also serve the field, labelled
     * with the values that made them candidates.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private static function columnNote(array $item): array
    {
        $field = (string) ($item['field'] ?? '');
        $label = strtolower(self::FIELD_LABELS[$field] ?? $field);
        $noun = self::VALUE_NOUNS[$field] ?? $label;
        $header = (string) ($item['header'] ?? '');
        $samples = array_map('strval', is_array($item['samples'] ?? null) ? $item['samples'] : []);
        $rivals = is_array($item['rivals'] ?? null) ? $item['rivals'] : [];

        $options = [];
        $candidates = is_array($item['candidates'] ?? null) ? $item['candidates'] : [];
        // The reader lists the columns that would do, the chosen one first; this
        // only labels them for a person, so the payload stays the one source of
        // truth for what the question is offering.
        foreach (is_array($item['options'] ?? null) ? $item['options'] : [] as $option) {
            if (!is_array($option)) {
                continue;
            }
            $column = (int) ($option['column'] ?? 0);
            $options[] = [
                'value' => (string) $column,
                'label' => self::columnLabel((string) ($option['header'] ?? ''), $column),
                'sample' => implode(', ', array_slice(
                    array_map('strval', is_array($option['samples'] ?? null) ? $option['samples'] : []),
                    0,
                    3
                )),
            ];
        }
        $chosen = (int) ($item['column'] ?? 0);
        if ($options === []) {
            $options[] = [
                'value' => (string) $chosen,
                'label' => self::columnLabel($header, $chosen),
                'sample' => implode(', ', array_slice($samples, 0, 3)),
            ];
        }

        $conflict = ($item['code'] ?? '') === 'column_conflict';
        $match = (string) ($item['match'] ?? 'inferred');
        $known = ($item['heading_known'] ?? false) === true;
        // A heading the reader recognised is a heading that says what the column
        // is: blaming it for a doubt the values caused would be a false statement
        // about the operator's own sheet.
        $named = in_array($match, ['exact', 'prefix', 'contains', 'fuzzy', 'confirmed'], true) || $known;
        // A numeric cell such as “7,410” is a value, not a heading. Keep the
        // older, more specific wording for real but unrecognised headings.
        $valueHeading = $match === 'inferred' && $header !== ''
            && is_numeric(str_replace([',', ' '], '', $header));
        $rivalLabels = array_map(
            static fn ($rival): string => strtolower(self::FIELD_LABELS[(string) $rival] ?? (string) $rival),
            $rivals
        );

        if ($header === '') {
            $detail = 'The column has no heading, and its values (' . self::values($samples)
                . ') look like ' . $noun . '.';
            if ($rivals !== []) {
                $detail .= ' The same numbers could also be a ' . implode(' or a ', $rivalLabels) . '.';
            } elseif ($conflict) {
                $detail .= ' Another column in the same table would serve as well.';
            }
        } elseif ($match === 'fuzzy') {
            // A heading a letter or two from the name: the reader understood it,
            // and says which way it read it rather than pretending it was exact.
            $detail = 'The heading “' . $header . '” is a letter or two from the ' . $label
                . ', and its values (' . self::values($samples) . ') ';
            if ($rivals !== []) {
                $detail .= 'could also be a ' . implode(' or a ', $rivalLabels)
                    . ', so the numbers alone do not settle it.';
            } elseif ($conflict) {
                $detail .= 'agree with it, but another column in the same table would serve as '
                    . 'well, so which one holds the ' . $label . ' is not settled.';
            } else {
                $detail .= 'agree with it.';
            }
        } elseif ($named) {
            $detail = 'The heading “' . $header . '” says this is the ' . $label . ', and ';
            if ($rivals !== []) {
                $detail .= 'its values (' . self::values($samples) . ') could also be a '
                    . implode(' or a ', $rivalLabels) . ', so the numbers alone do not settle it.';
            } elseif ($conflict) {
                $detail .= 'another column in the same table would serve as well, so which one '
                    . 'holds the ' . $label . ' is not settled by the headings.';
            } else {
                $detail .= 'its values (' . self::values($samples) . ') do not all agree with it.';
            }
        } elseif ($valueHeading) {
            // An inferred reading may have been made from a data row rather than
            // a real heading. Do not call that data (“7,410”) the heading: say
            // what the reader used and give the operator a concrete next step.
            $detail = 'The reader used the values in ' . self::columnLabel('', $chosen)
                . ' as a clue for the ' . $label . ' (' . self::values($samples) . '), but could not confirm a heading. '
                . 'The text “' . $header . '” is a sheet value, not a confirmed column name. '
                . 'Choose the column that contains the ' . $label . ' below.';
            if ($rivals !== []) {
                $detail .= ' The same values could also be a ' . implode(' or a ', $rivalLabels)
                    . ', so the values alone do not decide it.';
            } elseif ($conflict) {
                $detail .= ' Another column in the same table would serve as well.';
            }
        } else {
            // The heading is not a name the reader knew, so the column was read
            // from its values — which is exactly what the sentence says, instead of
            // blaming a heading that may name the column perfectly well.
            $detail = 'The heading “' . $header . '” is not a name the reader knew, so the column '
                . 'was read from its values (' . self::values($samples) . '), which look like '
                . $noun . '.';
            if ($rivals !== []) {
                $detail .= ' The same numbers could also be a ' . implode(' or a ', $rivalLabels)
                    . ', so the values alone do not decide it.';
            } elseif ($conflict) {
                $detail .= ' Another column in the same table would serve as well.';
            }
        }

        // Two columns that would both do are two options, and the operator is told
        // so in words: a question whose choices are "column E" and "column F" is a
        // question nobody can answer.
        if ($conflict) {
            $rivalColumns = array_values(array_filter(
                $options,
                static fn (array $option): bool => $option['value'] !== (string) $chosen
            ));
            if ($rivalColumns !== []) {
                $phrases = [self::columnLabel($header, $chosen)];
                foreach ($rivalColumns as $option) {
                    $phrases[] = $option['label']
                        . ($option['sample'] === '' ? '' : ' (' . $option['sample'] . ')');
                }
                $detail .= ' The column is not picked for you: ' . implode(' or ', $phrases)
                    . ' would do.';
            }
        }

        return [
            'code' => (string) ($item['code'] ?? 'column_uncertain'),
            'kind' => 'columns',
            'state' => 'check',
            'field' => $field,
            'title' => 'Check the ' . $label . ' column',
            'detail' => $detail,
            // The reader writes the question; this only says it when the payload
            // is older than the question it is asking.
            'question' => (string) (
                ($item['question'] ?? '') !== ''
                    ? $item['question']
                    : 'Which column holds the ' . $label . '?'
            ),
            'suggested' => (string) $chosen,
            'options' => $options,
            'confidence' => (string) ($item['confidence'] ?? 'low'),
            'column' => $chosen,
            'candidates' => $candidates,
            'table_row' => (int) ($item['table_row'] ?? 0),
        ];
    }

    /**
     * "The same bars are on two worksheets" — a summary sheet beside a schedule
     * doubles the steel if it is imported twice, and deleting it silently is a
     * decision only the engineer can make.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private static function sheetRepeatNote(array $item): array
    {
        $sheets = array_map('strval', is_array($item['sheets'] ?? null) ? $item['sheets'] : []);
        $rows = (int) ($item['rows'] ?? 0);
        $pieces = (int) ($item['pieces'] ?? 0);
        $details = is_array($item['details'] ?? null) ? $item['details'] : [];
        $first = is_array($details[0] ?? null) ? $details[0] : [];

        $example = '';
        if ($first !== []) {
            $bits = [];
            if ((int) ($first['diameter_mm'] ?? 0) > 0) {
                $bits[] = 'Ø' . (int) $first['diameter_mm'];
            }
            if ((int) ($first['length_mm'] ?? 0) > 0) {
                $bits[] = self::mm((int) $first['length_mm']);
            }
            if ((int) ($first['quantity'] ?? 0) > 0) {
                $bits[] = '× ' . (int) $first['quantity'];
            }
            $where = array_values(array_filter(array_map(
                static fn ($sheet): string => is_string($sheet) ? '“' . $sheet . '”' : '',
                is_array($first['sheets'] ?? null) ? $first['sheets'] : []
            )));
            if ($bits !== []) {
                $example = ' For example ' . implode(' ', $bits)
                    . ($where === [] ? '' : ' appears on ' . implode(' and ', $where)) . '.';
            }
        }

        $kept = ($item['code'] ?? '') === 'repeats_kept';

        return [
            'code' => (string) ($item['code'] ?? 'duplicate_across_sheets'),
            'kind' => 'sheets',
            'state' => $kept ? 'ok' : 'check',
            'title' => self::plural($rows, 'bar line appears', 'bar lines appear')
                . ' on more than one worksheet',
            'detail' => 'The same bar lines were read from '
                . ($sheets === [] ? 'two worksheets' : implode(' and ', array_map(
                    static fn (string $sheet): string => '“' . $sheet . '”',
                    $sheets
                )))
                . '.' . $example
                . ($kept
                    ? ' They were kept, as you asked, so the plan counts both copies.'
                    : ' If one sheet summarises the other, the plan counts the steel twice.'),
            'question' => $kept ? null : 'Import them once, or keep both copies?',
            'suggested' => 'drop',
            'options' => $kept ? [] : [
                [
                    'value' => 'drop',
                    'label' => 'Import them once',
                    'sample' => 'the second copy of ' . self::plural($rows, 'line', 'lines')
                        . ' is listed as skipped',
                ],
                [
                    'value' => 'keep',
                    'label' => 'Keep both copies',
                    'sample' => self::plural($pieces, 'piece', 'pieces') . ' counted twice',
                ],
            ],
            'rows' => $rows,
            'pieces' => $pieces,
            'sheets' => $sheets,
            'details' => array_slice($details, 0, 10),
        ];
    }

    /**
     * Legend lines printed inside a schedule — "1) Lengths are not all in the same
     * unit." They are the sheet explaining itself, so they are named and left out
     * rather than reported as rows the operator has to fix.
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private static function noteRowsNote(array $item): array
    {
        $details = is_array($item['details'] ?? null) ? $item['details'] : [];
        $bits = [];
        foreach (array_slice($details, 0, self::LISTED) as $detail) {
            if (!is_array($detail)) {
                continue;
            }
            $text = trim((string) ($detail['label'] ?? ''));
            if ($text === '') {
                continue;
            }
            $row = (int) ($detail['source_row'] ?? 0);
            $bits[] = '“' . $text . '”' . ($row > 0 ? ' (row ' . $row . ')' : '');
        }

        // The count in the title is every note line, so the detail may not stop at
        // four of five without saying so: "5 note lines skipped" followed by four
        // names reads as one line the operator is not being shown.
        $rows = (int) ($item['rows'] ?? count($details));
        $more = max(0, $rows - count($bits));

        return [
            'code' => 'note_rows_skipped',
            'kind' => 'skipped',
            'state' => 'ok',
            'title' => self::plural($rows, 'note line', 'note lines')
                . ' skipped',
            'detail' => ($bits === []
                ? 'The sheet explains itself inside the table.'
                : implode('; ', $bits) . ($more > 0 ? ' and ' . $more . ' more' : '') . '.')
                . ' These lines are commentary, not bars, so they are left out of the import —'
                . ' nothing is asked about them and no total counts them.',
            'rows' => (int) ($item['rows'] ?? count($details)),
            'details' => array_slice($details, 0, 10),
        ];
    }

    /**
     * "The repeated header dropped the Qty heading; the block above has it."
     *
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private static function borrowedNote(array $item): array
    {
        $entries = is_array($item['borrowed'] ?? null) ? $item['borrowed'] : [];
        $bits = [];
        foreach (array_slice($entries, 0, 3) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $field = (string) ($entry['field'] ?? '');
            $label = strtolower(self::FIELD_LABELS[$field] ?? $field);
            $header = (string) ($entry['header'] ?? '');
            $samples = array_map('strval', is_array($entry['samples'] ?? null) ? $entry['samples'] : []);
            $bits[] = 'the ' . $label . ' (column ' . self::columnLabel($header, (int) ($entry['column'] ?? 0))
                . ', values ' . self::values($samples) . ') was completed from the block above '
                . '(heading row ' . (int) ($entry['from_row'] ?? 0) . ')';
        }

        return [
            'code' => 'columns_borrowed',
            'kind' => 'columns',
            'state' => 'ok',
            'title' => 'A repeated heading was completed from the block above',
            'detail' => ($bits === [] ? 'A block repeated its headings and dropped one.' : ucfirst(implode('; ', $bits)) . '.')
                . ' The heading is in the same column and the values below it agree, so the block'
                . ' reads like the one above it.',
            'fields' => is_array($item['fields'] ?? null) ? $item['fields'] : [],
            'borrowed' => array_slice($entries, 0, 6),
        ];
    }

    /** "“Dia (mm)”" or "column D" when the heading is blank. */
    private static function columnLabel(string $header, int $column): string
    {
        if (trim($header) !== '') {
            return '“' . $header . '”';
        }
        $letter = '';
        $index = $column;
        do {
            $letter = chr(65 + ($index % 26)) . $letter;
            $index = intdiv($index, 26) - 1;
        } while ($index >= 0);
        return 'column ' . $letter;
    }

    /** "12, 16, 20" — the values that made a column a candidate. */
    private static function values(array $samples): string
    {
        $samples = array_values(array_filter(array_map('strval', $samples), static fn (string $s): bool => $s !== ''));
        return $samples === [] ? 'unrecognised values' : implode(', ', array_slice($samples, 0, 4));
    }

    private static function plural(int $count, string $one, string $many): string
    {
        return self::count($count) . ' ' . ($count === 1 ? $one : $many);
    }

    private static function count(int $count): string
    {
        return number_format($count, 0, '.', ' ');
    }

    /** 2450 → "2 450 mm". */
    private static function mm(int $mm): string
    {
        return self::count($mm) . ' mm';
    }
}
