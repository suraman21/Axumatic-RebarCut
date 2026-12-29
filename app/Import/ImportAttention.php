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
        foreach ($notes as $note) {
            if (($note['state'] ?? '') === 'check' && isset($note['field'])) {
                $checking[(string) $note['field']] = (string) ($note['question'] ?? $note['detail'] ?? '');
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
                if (($column['match'] ?? 'exact') !== 'exact') {
                    $state = 'interpreted';
                    $note = '“' . (string) ($column['header'] ?? '') . '” understood as ' . strtolower($label);
                }
                if ($field === 'length_mm' || $field === 'spacing_mm') {
                    $unit = (string) ($column['unit'] ?? '');
                }
            }
            if (isset($checking[$field])) {
                $state = 'check';
                $note = $checking[$field];
            }
            $fields[] = [
                'field' => $field,
                'label' => $label,
                'header' => is_array($column) ? (string) ($column['header'] ?? '') : '',
                'state' => $state,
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
                'title' => self::plural((int) ($item['rows'] ?? 0), 'row needs', 'rows need') . ' attention',
                'detail' => 'They stay in the preview with the reason against them, and they are '
                    . 'left out of the plan until they are fixed.',
                'rows' => (int) ($item['rows'] ?? 0),
            ],
            'several_tables' => [
                'code' => 'several_tables',
                'kind' => 'tables',
                'title' => self::plural((int) ($item['tables'] ?? 0), 'table', 'tables') . ' found on this worksheet',
                'detail' => self::plural((int) ($item['rows'] ?? 0), 'row', 'rows')
                    . ' were read from all of them — a schedule is often split by structure.',
                'state' => 'ok',
            ],
            'columns_interpreted' => self::interpretedNote($item, $columns),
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
        $bits = [];
        foreach (is_array($item['fields'] ?? null) ? $item['fields'] : [] as $field) {
            $column = $columns[(string) $field] ?? null;
            if (!is_array($column)) {
                continue;
            }
            $bits[] = '“' . (string) ($column['header'] ?? '') . '” → '
                . strtolower(self::FIELD_LABELS[(string) $field] ?? (string) $field);
        }

        return [
            'code' => 'columns_interpreted',
            'kind' => 'columns',
            'state' => 'ok',
            'title' => 'Columns understood from their headings',
            'detail' => $bits === []
                ? 'Some headings were not spelled the usual way.'
                : 'These headings were not spelled the usual way, but the values fit: '
                    . implode('; ', $bits) . '.',
        ];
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
