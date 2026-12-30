<?php

declare(strict_types=1);

namespace App\Import;

/**
 * What the operator sees before choosing to optimise: the rows as understood,
 * the ones that need attention, and the per-diameter totals used to sanity-check
 * the import against the drawings ("Ø12: 60 pieces, 160.9 m").
 */
final class ImportPreview
{
    /**
     * @param list<ScheduleRow> $rows
     * @param array<string,mixed> $sheet
     * @param array<string,mixed> $header
     * @param array<string,mixed> $units
     * @param array<string,array<string,mixed>> $columns
     * @param list<array<string,mixed>> $notes
     * @param array<string,mixed> $duplicates
     * @param list<array<string,mixed>> $tables
     * @param list<array<string,mixed>> $skipped
     * @param list<array<string,mixed>> $tablesIncomplete
     */
    private function __construct(
        public readonly array $sheet,
        public readonly array $header,
        public readonly array $units,
        public readonly array $rows,
        public readonly array $columns = [],
        public readonly array $notes = [],
        public readonly array $duplicates = [],
        public readonly array $tables = [],
        public readonly array $skipped = [],
        public readonly array $tablesIncomplete = [],
        public readonly array $answers = [],
        public readonly array $totals = [],
    ) {
    }

    /**
     * @param list<ScheduleRow> $rows
     * @param array<string,mixed> $sheet
     * @param array<string,mixed> $header
     * @param array<string,mixed> $units
     * @param array<string,array<string,mixed>> $columns
     * @param list<array<string,mixed>> $notes
     * @param array<string,mixed> $duplicates
     * @param list<array<string,mixed>> $tables
     * @param list<array<string,mixed>> $skipped
     * @param list<array<string,mixed>> $tablesIncomplete
     */
    public static function from(
        array $sheet,
        array $header,
        array $units,
        array $rows,
        array $columns = [],
        array $notes = [],
        array $duplicates = [],
        array $tables = [],
        array $skipped = [],
        array $tablesIncomplete = [],
        array $answers = [],
        array $totals = [],
    ): self {
        return new self(
            $sheet,
            $header,
            [
                'length' => in_array($units['length'] ?? 'mm', ['mm', 'cm', 'm'], true)
                    ? (string) ($units['length'] ?? 'mm')
                    : 'mm',
                'unit' => in_array($units['unit'] ?? 'mm', ['mm', 'cm', 'm'], true)
                    ? (string) ($units['unit'] ?? 'mm')
                    : 'mm',
                'source' => (string) ($units['source'] ?? 'default'),
                'ambiguous' => (bool) ($units['ambiguous'] ?? false),
                'mixed' => (bool) ($units['mixed'] ?? false),
                'header' => (string) ($units['header'] ?? ''),
                'candidates' => is_array($units['candidates'] ?? null) ? array_values($units['candidates']) : [],
                'samples' => is_array($units['samples'] ?? null) ? array_values($units['samples']) : [],
            ],
            array_values($rows),
            $columns,
            $notes,
            $duplicates,
            array_values($tables),
            array_values($skipped),
            array_values($tablesIncomplete),
            $answers,
            $totals,
        );
    }

    /**
     * Did the rows add up to what the sheet says they add up to?
     *
     * `null` is "nothing to compare" — a sheet that prints no totals, or one whose
     * numbers were weights and areas. Only `false` is a warning, and it is the one
     * warning a per-row check can never produce: the row that was never read.
     */
    public function totalsAgree(): ?bool
    {
        $agree = $this->totals['agree'] ?? null;
        return is_bool($agree) ? $agree : null;
    }

    /**
     * The number the sheet claims, and the number that was read — the pair the
     * warning is written from ("the sheet says 104, this import holds 28").
     *
     * @return array<string,mixed>|null
     */
    public function totalsClaim(): ?array
    {
        $mismatches = is_array($this->totals['mismatches'] ?? null) ? $this->totals['mismatches'] : [];
        $worst = null;
        foreach ($mismatches as $figure) {
            if (!is_array($figure)) {
                continue;
            }
            if ($worst === null || (float) $figure['value'] > (float) $worst['value']) {
                $worst = $figure;
            }
        }
        if ($worst === null) {
            return null;
        }
        return [
            'label' => (string) ($worst['label'] ?? ''),
            'value' => (float) ($worst['value'] ?? 0),
            'read' => (float) ($worst['read'] ?? 0),
            'source_row' => (int) ($worst['source_row'] ?? 0),
            'sheet_index' => (int) ($worst['sheet_index'] ?? 0),
            'sheet' => (string) ($worst['sheet'] ?? ''),
            'scope' => (string) ($worst['scope'] ?? 'sheet'),
            'expected_pieces' => (int) ($worst['expected_pieces'] ?? 0),
            'expected_length_mm' => (int) ($worst['expected_length_mm'] ?? 0),
        ];
    }

    /** The question that has to be answered before the plan is built, if any. */
    public function openQuestion(): ?array
    {
        foreach ($this->notes as $note) {
            if (($note['state'] ?? '') === 'check') {
                return $note;
            }
        }
        return null;
    }

    public function needsAttention(): int
    {
        $count = 0;
        foreach ($this->notes as $note) {
            if (($note['state'] ?? '') !== 'ok') {
                $count++;
            }
        }
        return $count;
    }

    /** @return list<ScheduleRow> */
    public function importableRows(): array
    {
        return array_values(array_filter($this->rows, static fn (ScheduleRow $row): bool => $row->isValid()));
    }

    /** @return list<ScheduleRow> */
    public function flaggedRows(): array
    {
        return array_values(array_filter($this->rows, static fn (ScheduleRow $row): bool => !$row->isValid()));
    }

    public function importablePieces(): int
    {
        return array_sum(array_map(
            static fn (ScheduleRow $row): int => $row->quantity ?? 0,
            $this->importableRows()
        ));
    }

    public function importableLengthMm(): int
    {
        return array_sum(array_map(
            static fn (ScheduleRow $row): int => $row->totalLengthMm(),
            $this->importableRows()
        ));
    }

    /**
     * Totals per diameter, in the order they appear in the sheet.
     *
     * @return list<array{diameter_mm:int,grade:string,rows:int,pieces:int,total_length_mm:int}>
     */
    public function byDiameter(): array
    {
        $groups = [];
        foreach ($this->importableRows() as $row) {
            $key = $row->groupKey();
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'diameter_mm' => (int) $row->diameterMm,
                    'grade' => $row->grade,
                    'rows' => 0,
                    'pieces' => 0,
                    'total_length_mm' => 0,
                ];
            }
            $groups[$key]['rows']++;
            $groups[$key]['pieces'] += (int) $row->quantity;
            $groups[$key]['total_length_mm'] += $row->totalLengthMm();
        }
        return array_values($groups);
    }

    /** @return array<string,mixed> */
    public function summary(): array
    {
        return [
            'rows' => count($this->rows),
            'importable_rows' => count($this->importableRows()),
            'flagged_rows' => count($this->flaggedRows()),
            'pieces' => $this->importablePieces(),
            'total_length_mm' => $this->importableLengthMm(),
            'by_diameter' => $this->byDiameter(),
            'tables' => count($this->tables),
            // Blocks that were found and could not be read. Non-zero means the
            // plan covers part of the workbook — and every screen that shows the
            // plan says so, because "optimal" over half a schedule is not optimal.
            'blocks_unread' => count($this->tablesIncomplete),
            'skipped' => count($this->skipped),
            // The sheet's own total, when it printed one: a number the plan can be
            // held against. `null` means there was nothing to check.
            'totals_agree' => $this->totalsAgree(),
            'totals_expected' => $this->totalsClaim(),
            'sheets' => is_array($this->sheet['sheets'] ?? null) ? count($this->sheet['sheets']) : 1,
            'needs_attention' => $this->needsAttention(),
            'open_question' => $this->openQuestion(),
        ];
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'sheet' => $this->sheet,
            'header' => $this->header,
            'units' => $this->units,
            'columns' => $this->columns,
            // An empty mapping is an object on the wire (`{}`), not `[]`: the
            // screen spreads it into the next request.
            'answers' => [
                'mapping' => ($this->answers['mapping'] ?? []) === []
                    ? new \stdClass()
                    : $this->answers['mapping'],
                'dedupe' => $this->answers['dedupe'] ?? null,
                'length_unit' => $this->answers['length_unit'] ?? null,
                // "Plan the rest without the block you could not read."
                'incomplete' => $this->answers['incomplete'] ?? null,
            ],
            'fields' => ImportAttention::fields($this->columns, $this->units, $this->notes),
            'notes' => $this->notes,
            'duplicates' => $this->duplicates,
            'tables' => $this->tables,
            'tables_incomplete' => $this->tablesIncomplete,
            // Every figure the sheet printed under the schedule, and what the
            // import read in its place: the evidence behind `summary.totals_agree`.
            'totals' => $this->totals,
            'skipped' => $this->skipped,
            'rows' => array_map(static fn (ScheduleRow $row): array => $row->toArray(), $this->rows),
            'summary' => $this->summary(),
        ];
    }
}
