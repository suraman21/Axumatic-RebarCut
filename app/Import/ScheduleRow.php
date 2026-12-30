<?php

declare(strict_types=1);

namespace App\Import;

/**
 * One line of a Bar Bending Schedule, as the application understands it.
 *
 * Read-only and already sanitised: strings trimmed and capped, numbers int or
 * null, unit-converted to millimetres by the reader and re-checked here. A row
 * with problems is still kept — the operator sees the original line with a
 * message next to it instead of a row that silently vanished.
 */
final class ScheduleRow
{
    /**
     * @param list<array{field:string,code:string,value:string,message:string}> $problems
     * @param array<string,string> $raw original cells, header => value
     */
    public function __construct(
        public readonly int $sourceRow,
        public readonly string $barMark,
        public readonly string $memberRef,
        public readonly ?int $diameterMm,
        public readonly ?int $lengthMm,
        public readonly ?int $quantity,
        public readonly string $grade,
        public readonly ?int $spacingMm,
        public readonly string $notes,
        public readonly array $raw,
        public readonly array $problems,
        public readonly int $sheetIndex = 0,
        public readonly string $sheetName = '',
    ) {
    }

    public function isValid(): bool
    {
        return $this->problems === [];
    }

    public function totalLengthMm(): int
    {
        return ($this->lengthMm ?? 0) * ($this->quantity ?? 0);
    }

    /** Stable grouping key: bars are only interchangeable within one diameter/grade. */
    public function groupKey(): string
    {
        return ($this->diameterMm ?? 0) . '|' . $this->grade;
    }

    /** Human label for the sheet row, e.g. "F1 Ø12 · row 4". */
    public function label(): string
    {
        $bits = [];
        if ($this->barMark !== '') {
            $bits[] = $this->barMark;
        }
        if ($this->memberRef !== '') {
            $bits[] = $this->memberRef;
        }
        if ($this->diameterMm !== null) {
            $bits[] = 'Ø' . $this->diameterMm;
        }
        if ($this->sheetName !== '') {
            $bits[] = 'sheet “' . $this->sheetName . '”';
        }
        $bits[] = 'row ' . $this->sourceRow;
        return implode(' ', $bits);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'sheet_index' => $this->sheetIndex,
            'sheet_name' => $this->sheetName,
            // ``sheet`` is kept as a convenient alias for the skipped-row and
            // totals payloads, which already use that name.
            'sheet' => $this->sheetName,
            'source_row' => $this->sourceRow,
            'bar_mark' => $this->barMark,
            'member_ref' => $this->memberRef,
            'diameter_mm' => $this->diameterMm,
            'length_mm' => $this->lengthMm,
            'quantity' => $this->quantity,
            'grade' => $this->grade,
            'spacing_mm' => $this->spacingMm,
            'notes' => $this->notes,
            'total_length_mm' => $this->totalLengthMm(),
            'status' => $this->isValid() ? 'ok' : 'flagged',
            'problems' => $this->problems,
            'raw' => $this->raw,
        ];
    }
}
