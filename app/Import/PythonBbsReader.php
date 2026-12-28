<?php

declare(strict_types=1);

namespace App\Import;

use App\Process\ProcessResult;
use App\Process\ProcessRunner;
use App\Support\Text;

/**
 * Runs `python -m optimizer.bbs` and turns its stdout into an array.
 *
 * Failure mapping (docs/SYSTEM-DESIGN.md §7):
 *   - timeout / no output / bad JSON / wrong shape  → E1003 (could not be read)
 *   - no header row                                 → E2001
 *   - required columns missing                      → E2002
 *   - unsupported file type                         → E1001
 *
 * The child's exit code is never trusted on its own: a zero exit with garbage
 * stdout is still an error, because PHP is the side that decides what is true.
 */
final class PythonBbsReader implements BbsReader
{
    public function __construct(
        private readonly ProcessRunner $runner,
        private readonly float $timeoutS = 30.0,
    ) {
    }

    public function inspect(string $path): array
    {
        $payload = $this->call(['inspect', '--file', $path]);

        $sheets = $payload['sheets'] ?? null;
        if (!is_array($sheets) || $sheets === []) {
            throw new ImportException('E1003', 'The workbook has no readable sheets.');
        }

        $clean = [];
        foreach (array_values($sheets) as $index => $sheet) {
            if (!is_array($sheet)) {
                continue;
            }
            $header = is_array($sheet['header'] ?? null) ? $sheet['header'] : null;
            $clean[] = [
                'index' => is_int($sheet['index'] ?? null) ? $sheet['index'] : $index,
                'name' => self::text($sheet['name'] ?? '', 80),
                'detected_rows' => is_int($sheet['detected_rows'] ?? null) ? $sheet['detected_rows'] : 0,
                'header' => $header === null ? null : [
                    'row_index' => (int) ($header['row_index'] ?? 0),
                    'columns' => self::intMap($header['columns'] ?? []),
                    'headers' => array_map(
                        static fn ($cell): string => self::text($cell, 60),
                        array_slice(is_array($header['headers'] ?? null) ? array_values($header['headers']) : [], 0, 40)
                    ),
                    'missing' => array_values(array_filter(
                        array_map(
                            static fn ($field): string => self::text($field, 32),
                            is_array($header['missing'] ?? null) ? $header['missing'] : []
                        )
                    )),
                ],
                'sample_rows' => self::grid($sheet['sample_rows'] ?? [], 3, 40),
            ];
        }

        if ($clean === []) {
            throw new ImportException('E1003', 'The workbook has no readable sheets.');
        }

        return ['format' => self::text($payload['format'] ?? '', 10), 'sheets' => $clean];
    }

    public function parse(
        string $path,
        int $sheetIndex = 0,
        array $mapping = [],
        string $defaultGrade = '',
        string $lengthUnit = 'mm',
    ): array {
        $arguments = ['parse', '--file', $path, '--sheet', (string) $sheetIndex, '--out', '-'];
        if ($defaultGrade !== '') {
            $arguments[] = '--grade';
            $arguments[] = $defaultGrade;
        }
        if ($lengthUnit !== 'mm') {
            $arguments[] = '--length-unit';
            $arguments[] = $lengthUnit;
        }
        if ($mapping !== []) {
            $parts = [];
            foreach ($mapping as $field => $column) {
                $parts[] = $field . '=' . (int) $column;
            }
            $arguments[] = '--map';
            $arguments[] = implode(',', $parts);
        }

        $payload = $this->call($arguments);

        $rows = $payload['rows'] ?? null;
        if (!is_array($rows)) {
            throw new ImportException('E1003', 'The schedule could not be read into rows.');
        }

        $cleanRows = [];
        foreach (array_values($rows) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cleanRows[] = [
                'source_row' => (int) ($row['source_row'] ?? 0),
                'bar_mark' => self::text($row['bar_mark'] ?? '', 64),
                'member_ref' => self::text($row['member_ref'] ?? '', 120),
                'diameter_mm' => self::intOrNull($row['diameter_mm'] ?? null),
                'length_mm' => self::intOrNull($row['length_mm'] ?? null),
                'quantity' => self::intOrNull($row['quantity'] ?? null),
                'grade' => self::text($row['grade'] ?? '', 32),
                'spacing_mm' => self::intOrNull($row['spacing_mm'] ?? null),
                'notes' => self::text($row['notes'] ?? '', 255),
                'raw' => self::stringMap($row['raw'] ?? [], 40),
                'problems' => self::problems($row['problems'] ?? []),
            ];
        }

        $header = is_array($payload['header'] ?? null) ? $payload['header'] : [];
        $sheet = is_array($payload['sheet'] ?? null) ? $payload['sheet'] : [];
        $units = is_array($payload['units'] ?? null) ? $payload['units'] : [];
        $stats = is_array($payload['stats'] ?? null) ? $payload['stats'] : [];

        return [
            'sheet' => [
                'index' => (int) ($sheet['index'] ?? $sheetIndex),
                'name' => self::text($sheet['name'] ?? '', 80),
            ],
            'header' => [
                'row_index' => (int) ($header['row_index'] ?? 0),
                'columns' => self::intMap($header['columns'] ?? []),
                'headers' => array_map(
                    static fn ($cell): string => self::text($cell, 60),
                    array_slice(is_array($header['headers'] ?? null) ? array_values($header['headers']) : [], 0, 40)
                ),
            ],
            'units' => [
                'length' => in_array($units['length'] ?? 'mm', ['mm', 'cm', 'm'], true)
                    ? (string) ($units['length'] ?? 'mm')
                    : 'mm',
            ],
            'rows' => $cleanRows,
            'stats' => [
                'rows' => (int) ($stats['rows'] ?? count($cleanRows)),
                'pieces' => (int) ($stats['pieces'] ?? 0),
                'pieces_flagged' => (int) ($stats['pieces_flagged'] ?? 0),
            ],
        ];
    }

    /**
     * @param list<string> $arguments subcommand plus flags
     */
    private function call(array $arguments): array
    {
        // The module path is part of the invocation, not a caller concern:
        // `python inspect ...` would try to run a file called "inspect", which is
        // exactly the kind of bug a recorded-runner test cannot see. argv is
        // [interpreter, -m, optimizer.bbs, inspect, --file, ...].
        $result = $this->runner->run(
            array_merge(['-m', 'optimizer.bbs'], $arguments),
            $this->timeoutS
        );

        $payload = $result->json();
        if ($payload !== null && ($payload['ok'] ?? false) === true) {
            return $payload;
        }

        if ($payload !== null && isset($payload['error']) && is_array($payload['error'])) {
            $code = self::text($payload['error']['code'] ?? '', 40);
            $message = self::text($payload['error']['message'] ?? '', 300);
            throw new ImportException(self::catalogueCode($code), $message);
        }

        throw new ImportException('E1003', self::explain($result));
    }

    /**
     * Reader codes → catalogue codes. A code we do not know is not shown to a
     * user; it becomes the generic "could not be read" and the detail keeps the
     * original code for whoever reads the log.
     */
    private static function catalogueCode(string $readerCode): string
    {
        return match ($readerCode) {
            'unreadable_workbook', 'missing_dependency', 'internal' => 'E1003',
            'unsupported_format' => 'E1001',
            'no_header' => 'E2001',
            'no_sheets', 'no_such_sheet' => 'E1003',
            'missing_columns', 'bad_mapping' => 'E2002',
            default => 'E1003',
        };
    }

    private static function explain(ProcessResult $result): string
    {
        if ($result->timedOut) {
            return 'Reading the file took too long and was stopped.';
        }
        if ($result->stdoutTruncated) {
            return 'The schedule was too large to read in one pass. Split it by structure.';
        }
        if ($result->exitCode !== 0) {
            return sprintf('The schedule reader stopped with exit code %d.', $result->exitCode);
        }
        return 'The schedule reader did not return usable JSON.';
    }

    /** @param array<string,mixed> $value */
    private static function problems($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $problems = [];
        foreach (array_slice(array_values($value), 0, 20) as $problem) {
            if (!is_array($problem)) {
                continue;
            }
            $problems[] = [
                'field' => self::text($problem['field'] ?? '', 32),
                'code' => self::text($problem['code'] ?? '', 40),
                'value' => self::text($problem['value'] ?? '', 80),
            ];
        }
        return $problems;
    }

    private static function text($value, int $max): string
    {
        return Text::clean($value, $max);
    }

    private static function intOrNull($value): ?int
    {
        return is_int($value) ? $value : null;
    }

    /** @return array<string,int> */
    private static function intMap($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $map = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && is_int($item)) {
                $map[$key] = $item;
            }
        }
        return $map;
    }

    /** @return array<string,string> */
    private static function stringMap($value, int $limit): array
    {
        if (!is_array($value)) {
            return [];
        }
        $map = [];
        foreach (array_slice($value, 0, $limit, true) as $key => $item) {
            if (is_string($key)) {
                $map[Text::cut($key, 60)] = self::text($item, 120);
            }
        }
        return $map;
    }

    /** @return list<list<string>> */
    private static function grid($value, int $rows, int $columns): array
    {
        if (!is_array($value)) {
            return [];
        }
        $grid = [];
        foreach (array_slice(array_values($value), 0, $rows) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $grid[] = array_map(
                static fn ($cell): string => self::text($cell, 60),
                array_slice(array_values($row), 0, $columns)
            );
        }
        return $grid;
    }
}
