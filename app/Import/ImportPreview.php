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
     * @param array<string,string> $units
     */
    private function __construct(
        public readonly array $sheet,
        public readonly array $header,
        public readonly array $units,
        public readonly array $rows,
    ) {
    }

    /**
     * @param list<ScheduleRow> $rows
     * @param array<string,mixed> $sheet
     * @param array<string,mixed> $header
     * @param array<string,string> $units
     */
    public static function from(array $sheet, array $header, array $units, array $rows): self
    {
        return new self(
            $sheet,
            $header,
            [
                'length' => in_array($units['length'] ?? 'mm', ['mm', 'cm', 'm'], true)
                    ? (string) ($units['length'] ?? 'mm')
                    : 'mm',
            ],
            array_values($rows),
        );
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
        ];
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'sheet' => $this->sheet,
            'header' => $this->header,
            'units' => $this->units,
            'rows' => array_map(static fn (ScheduleRow $row): array => $row->toArray(), $this->rows),
            'summary' => $this->summary(),
        ];
    }
}
