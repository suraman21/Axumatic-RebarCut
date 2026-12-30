<?php

declare(strict_types=1);

namespace App\Import;

use App\Support\Config;
use App\Support\Text;

/**
 * Second opinion on what the reader returned.
 *
 * Python normalises a spreadsheet; this class decides what the *application*
 * will believe, because the reader's output is untrusted input (it is produced
 * by a child process reading a file the user supplied). Every number is
 * range-checked here, so a hostile workbook cannot put a 900 m bar or a
 * 4 000 000-piece order into the database, and a mistakenly-read column shows
 * up as flagged rows instead of a nonsense cutting plan.
 */
final class RowValidator
{
    public const MIN_LENGTH_MM = 100;
    public const MAX_LENGTH_MM = 25_000;
    public const MAX_QUANTITY = 1_000;

    /** Wording for reader problem codes. The catalogue owns sentences, this owns fields. */
    private const PROBLEM_TEXT = [
        'empty' => 'is empty',
        'not_a_number' => 'is not a number',
        'not_positive' => 'must be greater than zero',
        'too_large' => 'is too large',
        'not_a_whole_number' => 'must be a whole number',
    ];

    private const FIELD_LABEL = [
        'diameter_mm' => 'Diameter',
        'length_mm' => 'Cutting length',
        'quantity' => 'Quantity',
        'grade' => 'Grade',
    ];

    /** @var list<int> */
    private array $diameters;

    /**
     * @param list<int> $diameterAllowlist
     */
    public function __construct(
        private readonly int $maxRows = 20_000,
        array $diameterAllowlist = [6, 8, 10, 12, 14, 16, 20, 24, 25, 28, 32, 36, 40],
    ) {
        $this->diameters = array_values(array_filter(array_map('intval', $diameterAllowlist)));
    }

    public static function fromConfig(Config $config): self
    {
        $defaults = ['allowlists.diameters_mm', [6, 8, 10, 12, 14, 16, 20, 24, 25, 28, 32, 36, 40]];
        /** @var list<int> $diameters */
        $diameters = array_map('intval', Text::listOf($config->get($defaults[0]), $defaults[1]));
        return new self($config->getInt('limits.max_rows', 20_000), $diameters);
    }

    /**
     * @param array<string,mixed> $payload output of BbsReader::parse()
     */
    public function review(array $payload): ImportPreview
    {
        $rawRows = $payload['rows'] ?? null;
        if (!is_array($rawRows)) {
            throw new ImportException('E1003', 'The schedule could not be read into rows.');
        }
        if (count($rawRows) > $this->maxRows) {
            throw new ImportException(
                'E1002',
                sprintf('%d rows is over the %d-row limit. Split the schedule by storey or structure.', count($rawRows), $this->maxRows)
            );
        }

        $rows = [];
        $payloadSheet = is_array($payload['sheet'] ?? null) ? $payload['sheet'] : [];
        foreach (array_values($rawRows) as $position => $rawRow) {
            if (!is_array($rawRow)) {
                continue;
            }
            $rows[] = $this->reviewRow($rawRow, $position + 1, $payloadSheet);
        }

        $columns = is_array($payload['columns'] ?? null) ? $payload['columns'] : [];
        $units = is_array($payload['units'] ?? null) ? $payload['units'] : [];

        return ImportPreview::from(
            is_array($payload['sheet'] ?? null) ? $payload['sheet'] : [],
            is_array($payload['header'] ?? null) ? $payload['header'] : [],
            $units,
            $rows,
            $columns,
            ImportAttention::notes(
                is_array($payload['attention'] ?? null) ? array_values($payload['attention']) : [],
                $columns,
                $units
            ),
            is_array($payload['duplicates'] ?? null) ? $payload['duplicates'] : [],
            is_array($payload['tables'] ?? null) ? array_values($payload['tables']) : [],
            is_array($payload['skipped'] ?? null) ? array_values($payload['skipped']) : [],
            is_array($payload['tables_incomplete'] ?? null) ? array_values($payload['tables_incomplete']) : [],
            is_array($payload['answers'] ?? null) ? $payload['answers'] : [],
            // The sheet's own arithmetic travels with the preview so the plan can
            // be held against it — the one check that sees a row that never was.
            is_array($payload['totals'] ?? null) ? $payload['totals'] : [],
        );
    }

    /**
     * @param array<string,mixed> $raw
     * @param array<string,mixed> $payloadSheet
     */
    private function reviewRow(array $raw, int $fallbackRow, array $payloadSheet = []): ScheduleRow
    {
        $problems = [];
        $sheetIndex = is_int($raw['sheet_index'] ?? null)
            ? $raw['sheet_index']
            : (is_int($payloadSheet['index'] ?? null) ? $payloadSheet['index'] : 0);
        $sheetName = self::text(
            $raw['sheet_name'] ?? $raw['sheet'] ?? $payloadSheet['name'] ?? '',
            80
        );
        $sourceRow = is_int($raw['source_row'] ?? null) && $raw['source_row'] > 0
            ? $raw['source_row']
            : $fallbackRow;

        foreach (self::normaliseProblems($raw['problems'] ?? []) as $problem) {
            $problems[] = $this->problemMessage(
                $problem['field'],
                $problem['code'],
                $problem['value'],
                $problem['source']
            );
        }

        $diameter = is_int($raw['diameter_mm'] ?? null) ? $raw['diameter_mm'] : null;
        $length = is_int($raw['length_mm'] ?? null) ? $raw['length_mm'] : null;
        $quantity = is_int($raw['quantity'] ?? null) ? $raw['quantity'] : null;

        // Only check a value the reader claims to have parsed; a value it
        // already rejected must not produce two competing messages.
        if ($diameter !== null && !in_array($diameter, $this->diameters, true)) {
            $problems[] = $this->message('diameter_mm', 'not_allowed', 'Ø' . $diameter . ' mm is not a stock bar size');
            $diameter = null;
        }
        if ($length !== null && ($length < self::MIN_LENGTH_MM || $length > self::MAX_LENGTH_MM)) {
            $problems[] = $this->message(
                'length_mm',
                'out_of_range',
                sprintf('%s mm is outside %s–%s mm', self::formatInt($length), self::formatInt(self::MIN_LENGTH_MM), self::formatInt(self::MAX_LENGTH_MM))
            );
            $length = null;
        }
        if ($quantity !== null && ($quantity < 1 || $quantity > self::MAX_QUANTITY)) {
            $problems[] = $this->message(
                'quantity',
                'out_of_range',
                sprintf('%s pieces is outside 1–%s', self::formatInt($quantity), self::formatInt(self::MAX_QUANTITY))
            );
            $quantity = null;
        }

        // Every problem carries its own location and origin.  A row number is
        // only meaningful together with its worksheet when a workbook contains
        // several schedules.
        foreach ($problems as &$problem) {
            $problem['source_row'] = $sourceRow;
            $problem['sheet_index'] = $sheetIndex;
            $problem['sheet_name'] = $sheetName;
        }
        unset($problem);

        return new ScheduleRow(
            sourceRow: $sourceRow,
            barMark: self::text($raw['bar_mark'] ?? '', 64),
            memberRef: self::text($raw['member_ref'] ?? '', 120),
            diameterMm: $diameter,
            lengthMm: $length,
            quantity: $quantity,
            grade: self::text($raw['grade'] ?? '', 32),
            spacingMm: is_int($raw['spacing_mm'] ?? null) && $raw['spacing_mm'] > 0 ? $raw['spacing_mm'] : null,
            notes: self::text($raw['notes'] ?? '', 255),
            raw: is_array($raw['raw'] ?? null) ? self::stringMap($raw['raw']) : [],
            problems: $problems,
            sheetIndex: $sheetIndex,
            sheetName: $sheetName,
        );
    }

    /**
     * @param mixed $value
     * @return list<array{field:string,code:string,value:string}>
     */
    private static function normaliseProblems($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $problems = [];
        foreach (array_slice(array_values($value), 0, 12) as $problem) {
            if (!is_array($problem)) {
                continue;
            }
            $field = is_string($problem['field'] ?? null) ? $problem['field'] : '';
            if (!array_key_exists($field, self::FIELD_LABEL)) {
                continue;
            }
            $problems[] = [
                'field' => $field,
                'code' => self::text($problem['code'] ?? '', 32),
                'value' => self::text($problem['value'] ?? '', 40),
                'source' => in_array($problem['source'] ?? 'reader', ['reader', 'validator'], true)
                    ? (string) ($problem['source'] ?? 'reader')
                    : 'reader',
            ];
        }
        return $problems;
    }

    /** @return array<string,mixed> */
    private function problemMessage(
        string $field,
        string $code,
        string $value,
        string $source = 'reader'
    ): array {
        $label = self::FIELD_LABEL[$field] ?? 'Value';
        $text = self::PROBLEM_TEXT[$code] ?? 'could not be read';
        $suffix = $value === '' ? '' : ' ("' . $value . '")';
        $source = $source === 'validator' ? 'validator' : 'reader';
        $causes = [
            'empty' => 'The workbook reader found no value in this cell.',
            'not_a_number' => 'The workbook reader could not convert this cell to a number.',
            'not_positive' => 'The workbook reader found a zero or negative value.',
            'too_large' => 'The workbook reader rejected the value as outside its safety limit; the unit may have been misread.',
            'not_a_whole_number' => 'The workbook reader found a fractional value where a whole number is required.',
        ];
        return [
            'field' => $field,
            'code' => $code,
            'value' => $value,
            'message' => $label . ' ' . $text . $suffix,
            'source' => $source,
            'cause' => $source === 'reader'
                ? ($causes[$code] ?? 'The workbook reader could not read this value.')
                : 'The application validator rejected the value returned by the workbook reader.',
            'remedy' => self::remedy($field, $code, $source),
        ];
    }

    /** @return array<string,mixed> */
    private function message(string $field, string $code, string $text): array
    {
        return [
            'field' => $field,
            'code' => $code,
            'value' => '',
            'message' => (self::FIELD_LABEL[$field] ?? 'Value') . ': ' . $text,
            'source' => 'validator',
            'cause' => 'The application validator rejected the parsed value: ' . $text,
            'remedy' => self::remedy($field, $code, 'validator'),
        ];
    }

    private static function remedy(string $field, string $code, string $source): string
    {
        $label = strtolower(self::FIELD_LABEL[$field] ?? 'value');
        if ($source === 'reader') {
            if ($code === 'too_large') {
                return 'Check the unit (mm, cm or m), correct the value, then import again; or use Manual mapping to choose the correct column.';
            }
            if ($code === 'not_a_number') {
                return 'Enter a numeric ' . $label . ' in the worksheet (with an explicit unit if needed), then import again; or use Manual mapping to choose the correct column.';
            }
            return 'Correct the ' . $label . ' cell in the worksheet, then import again; or use Manual mapping to choose the correct column.';
        }
        if ($code === 'not_allowed') {
            return 'Choose a listed stock diameter in the worksheet, or update the allowed sizes if this is intentional. The row stays out of the plan until it passes validation.';
        }
        if ($field === 'length_mm') {
            return 'Check the worksheet value and unit for a conversion error. Correct the cell or map the correct column; the row remains excluded until validation passes.';
        }
        return 'Correct the ' . $label . ' in the worksheet or choose the right column in Manual mapping. The row remains excluded until validation passes.';
    }

    private static function text($value, int $max): string
    {
        return Text::clean($value, $max);
    }

    /** @return array<string,string> */
    private static function stringMap(array $value): array
    {
        $map = [];
        foreach (array_slice($value, 0, 40, true) as $key => $item) {
            if (is_string($key)) {
                $map[Text::cut($key, 60)] = self::text($item, 120);
            }
        }
        return $map;
    }

    public static function formatInt(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }
}
