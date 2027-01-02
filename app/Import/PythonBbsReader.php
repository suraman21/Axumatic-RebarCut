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
            throw new ImportException('E1003', 'The schedule has no readable sheets.');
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
                'tables' => self::tables($sheet['tables'] ?? []),
                'score' => (float) ($sheet['score'] ?? 0),
                'best' => (bool) ($sheet['best'] ?? false),
                'sample_rows' => self::grid($sheet['sample_rows'] ?? [], 3, 40),
            ];
        }

        if ($clean === []) {
            throw new ImportException('E1003', 'The schedule has no readable sheets.');
        }

        return [
            'format' => self::text($payload['format'] ?? '', 10),
            'sheets' => $clean,
            'best_sheet' => (int) ($payload['best_sheet'] ?? 0),
        ];
    }

    public function parse(
        string $path,
        ?int $sheetIndex = null,
        array $mapping = [],
        string $defaultGrade = '',
        ?string $lengthUnit = null,
        ?string $dedupe = null,
        ?string $incomplete = null,
    ): array {
        // `--sheet` is absent unless the operator picked one: the reader then
        // chooses the worksheet itself, which is the whole point of "automatic
        // import first".
        $arguments = ['parse', '--file', $path, '--out', '-'];
        if ($sheetIndex !== null) {
            $arguments[] = '--sheet';
            $arguments[] = (string) $sheetIndex;
        }
        if ($defaultGrade !== '') {
            $arguments[] = '--grade';
            $arguments[] = $defaultGrade;
        }
        if ($lengthUnit !== null) {
            $arguments[] = '--length-unit';
            $arguments[] = $lengthUnit;
        }
        if ($dedupe !== null && in_array($dedupe, ['ask', 'drop', 'keep'], true)) {
            $arguments[] = '--dedupe';
            $arguments[] = $dedupe;
        }
        if ($incomplete === 'include_rest') {
            $arguments[] = '--incomplete';
            $arguments[] = 'include_rest';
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
                'sheet_index' => (int) ($row['sheet_index'] ?? 0),
                'sheet_name' => self::text($row['sheet_name'] ?? $row['sheet'] ?? '', 80),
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
                'index' => (int) ($sheet['index'] ?? 0),
                'name' => self::text($sheet['name'] ?? '', 80),
                'auto_selected' => (bool) ($sheet['auto_selected'] ?? false),
                'sheets_scanned' => (int) ($sheet['sheets_scanned'] ?? 1),
                'sheets' => self::sheetSummary($sheet['sheets'] ?? []),
            ],
            'header' => [
                'row_index' => (int) ($header['row_index'] ?? 0),
                'header_rows' => array_values(array_map(
                    static fn ($value): int => (int) $value,
                    is_array($header['header_rows'] ?? null) ? $header['header_rows'] : []
                )),
                'columns' => self::intMap($header['columns'] ?? []),
                'headers' => array_map(
                    static fn ($cell): string => self::text($cell, 60),
                    array_slice(is_array($header['headers'] ?? null) ? array_values($header['headers']) : [], 0, 40)
                ),
            ],
            'tables' => self::tables($payload['tables'] ?? []),
            'tables_incomplete' => self::incompleteTables($payload['tables_incomplete'] ?? []),
            'skipped' => self::skippedRows($payload['skipped'] ?? []),
            'columns' => self::columns($payload['columns'] ?? []),
            'answers' => self::answers($payload['answers'] ?? []),
            'units' => self::units($units),
            'rows' => $cleanRows,
            'duplicates' => self::duplicates($payload['duplicates'] ?? []),
            'attention' => self::attention($payload['attention'] ?? []),
            // The sheet's own arithmetic, checked against the rows that were
            // read. `null` means nothing could be checked, not that something is
            // wrong — the difference matters on every screen that shows it.
            'totals' => self::totals($payload['totals'] ?? []),
            'stats' => [
                'totals_agree' => is_bool($stats['totals_agree'] ?? null) ? $stats['totals_agree'] : null,
                'totals_checked' => (int) ($stats['totals_checked'] ?? 0),
                'rows' => (int) ($stats['rows'] ?? count($cleanRows)),
                'pieces' => (int) ($stats['pieces'] ?? 0),
                'pieces_flagged' => (int) ($stats['pieces_flagged'] ?? 0),
                'sheets' => (int) ($stats['sheets'] ?? 1),
                'tables' => (int) ($stats['tables'] ?? 0),
                'skipped' => (int) ($stats['skipped'] ?? 0),
                'excluded_rows' => (int) ($stats['excluded_rows'] ?? 0),
                'questions' => (int) ($stats['questions'] ?? 0),
            ],
        ];
    }


    /**
     * What the sheet says it adds up to, and whether the rows agree.
     *
     * Only the three numbers a plan can be checked against survive the
     * pass-through: how many pieces the sheet claims, how many were read, and
     * the label of the line that says so.
     *
     * @return array<string,mixed>
     */
    private static function totals($value): array
    {
        if (!is_array($value)) {
            return ['agree' => null, 'checked' => 0, 'figures' => [], 'mismatches' => []];
        }
        $figures = [];
        foreach (array_slice(is_array($value['figures'] ?? null) ? array_values($value['figures']) : [], 0, 12) as $figure) {
            if (!is_array($figure)) {
                continue;
            }
            $state = in_array($figure['state'] ?? '', ['agree', 'unchecked', 'disagree'], true)
                ? (string) $figure['state']
                : 'unchecked';
            $figures[] = [
                'sheet_index' => (int) ($figure['sheet_index'] ?? 0),
                'sheet' => self::text($figure['sheet'] ?? '', 80),
                'source_row' => (int) ($figure['source_row'] ?? 0),
                'label' => self::text($figure['label'] ?? '', 60),
                'value' => is_numeric($figure['value'] ?? null) ? (float) $figure['value'] : null,
                'diameter_mm' => self::intOrNull($figure['diameter_mm'] ?? null),
                'state' => $state,
                'unit' => self::text($figure['unit'] ?? '', 12),
                'read' => is_numeric($figure['read'] ?? null) ? (float) $figure['read'] : null,
                'expected_pieces' => is_numeric($figure['expected_pieces'] ?? null)
                    ? (int) $figure['expected_pieces']
                    : 0,
                'expected_length_mm' => is_numeric($figure['expected_length_mm'] ?? null)
                    ? (int) $figure['expected_length_mm']
                    : 0,
                'scope' => self::text($figure['scope'] ?? 'sheet', 16),
                'table_header_row' => is_int($figure['table_header_row'] ?? null)
                    ? $figure['table_header_row']
                    : null,
            ];
        }
        return [
            'agree' => is_bool($value['agree'] ?? null) ? $value['agree'] : null,
            'checked' => (int) ($value['checked'] ?? 0),
            'figures' => $figures,
            'mismatches' => array_values(array_filter($figures, static fn (array $figure): bool => $figure['state'] === 'disagree')),
        ];
    }

    /**
     * The unit question is answered by the model, not guessed by the UI: it
     * carries the column it applies to, whether it is still open, and the values
     * that make the three readings differ.
     *
     * @return array<string,mixed>
     */
    private static function units($value): array
    {
        if (!is_array($value)) {
            return ['length' => 'mm', 'unit' => 'mm', 'ambiguous' => false];
        }
        $unit = in_array($value['unit'] ?? 'mm', ['mm', 'cm', 'm'], true) ? (string) ($value['unit'] ?? 'mm') : 'mm';
        $samples = [];
        foreach (array_slice(is_array($value['samples'] ?? null) ? array_values($value['samples']) : [], 0, 3) as $sample) {
            if (!is_array($sample)) {
                continue;
            }
            $readings = is_array($sample['readings'] ?? null) ? $sample['readings'] : [];
            $samples[] = [
                'raw' => self::text($sample['raw'] ?? '', 24),
                'readings' => [
                    'mm' => (int) ($readings['mm'] ?? 0),
                    'cm' => (int) ($readings['cm'] ?? 0),
                    'm' => (int) ($readings['m'] ?? 0),
                ],
            ];
        }
        return [
            'length' => $unit,
            'unit' => $unit,
            'source' => self::text($value['source'] ?? 'default', 16),
            'ambiguous' => (bool) ($value['ambiguous'] ?? false),
            'mixed' => (bool) ($value['mixed'] ?? false),
            'header' => self::text($value['header'] ?? '', 60),
            'candidates' => array_values(array_filter(array_map(
                static fn ($candidate): string => in_array($candidate, ['mm', 'cm', 'm'], true) ? (string) $candidate : '',
                is_array($value['candidates'] ?? null) ? array_values($value['candidates']) : []
            ))),
            'samples' => $samples,
        ];
    }

    /** @return array<string,array{column:int,header:string,match:string,unit:string}> */
    private static function columns($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $columns = [];
        foreach ($value as $field => $entry) {
            if (!is_string($field) || !is_array($entry)) {
                continue;
            }
            $columns[$field] = [
                'column' => (int) ($entry['column'] ?? 0),
                'header' => self::text($entry['header'] ?? '', 60),
                'match' => in_array(
                    $entry['match'] ?? '',
                    ['exact', 'prefix', 'contains', 'fuzzy', 'assumed', 'inferred', 'confirmed'],
                    true
                )
                    ? (string) ($entry['match'] ?? 'assumed')
                    : 'assumed',
                'confidence' => in_array($entry['confidence'] ?? '', ['high', 'medium', 'low'], true)
                    ? (string) $entry['confidence']
                    : 'high',
                'table_row' => (int) ($entry['table_row'] ?? 0),
                'unit' => self::text($entry['unit'] ?? '', 3),
            ];
        }
        return $columns;
    }

    /**
     * The worksheets that were read, and how much came out of each — a workbook
     * that splits its bars over three sheets must say so.
     *
     * @return list<array{index:int,name:string,tables:int,tables_read:int,rows:int,selected:bool}>
     */
    private static function sheetSummary($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $sheets = [];
        foreach (array_slice(array_values($value), 0, 20) as $sheet) {
            if (!is_array($sheet)) {
                continue;
            }
            $sheets[] = [
                'index' => (int) ($sheet['index'] ?? 0),
                'name' => self::text($sheet['name'] ?? '', 80),
                'tables' => (int) ($sheet['tables'] ?? 0),
                'tables_read' => (int) ($sheet['tables_read'] ?? 0),
                'rows' => (int) ($sheet['rows'] ?? 0),
                'selected' => (bool) ($sheet['selected'] ?? false),
            ];
        }
        return $sheets;
    }

    /**
     * The decisions already taken — a confirmed column, an answered unit, an
     * answer about repeats on two worksheets — so the next request can carry
     * them instead of asking again.
     *
     * @return array{mapping:array<string,int>,dedupe:string|null,length_unit:string|null,incomplete:string|null}
     */
    private static function answers($value): array
    {
        if (!is_array($value)) {
            return ['mapping' => [], 'dedupe' => null, 'length_unit' => null, 'incomplete' => null];
        }
        $dedupe = $value['dedupe'] ?? null;
        $unit = $value['length_unit'] ?? null;
        $incomplete = $value['incomplete'] ?? null;
        return [
            'mapping' => self::intMap($value['mapping'] ?? []),
            'dedupe' => is_string($dedupe) && in_array($dedupe, ['drop', 'keep'], true) ? $dedupe : null,
            'length_unit' => is_string($unit) && in_array($unit, ['mm', 'cm', 'm'], true) ? $unit : null,
            // "The rest of the schedule may be planned without the block you could
            // not read" — the one answer that makes a partial plan legitimate.
            'incomplete' => $incomplete === 'include_rest' ? 'include_rest' : null,
        ];
    }

    /** @return array<string,string> field => high|medium|low */
    private static function confidenceMap($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $map = [];
        foreach ($value as $field => $level) {
            if (!is_string($field) || !is_string($level)) {
                continue;
            }
            if (in_array($level, ['high', 'medium', 'low'], true)) {
                $map[$field] = $level;
            }
        }
        return $map;
    }

    /** @return list<array<string,int>> */
    private static function tables($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $tables = [];
        foreach (array_slice(array_values($value), 0, 10) as $table) {
            if (!is_array($table)) {
                continue;
            }
            $tables[] = [
                'header_row' => (int) ($table['header_row'] ?? 0),
                'rows' => (int) ($table['rows'] ?? 0),
                'first_data_row' => (int) ($table['first_data_row'] ?? 0),
                'last_data_row' => (int) ($table['last_data_row'] ?? 0),
                // What the reader had to read from the values, and which block of
                // a side-by-side sheet this table is.
                'sheet_index' => (int) ($table['sheet_index'] ?? 0),
                'sheet_name' => self::text($table['sheet_name'] ?? '', 80),
                'confidence' => self::confidenceMap($table['confidence'] ?? []),
                'inferred' => array_values(array_filter(array_map(
                    static fn ($field): string => is_string($field) ? self::text($field, 32) : '',
                    is_array($table['inferred'] ?? null) ? $table['inferred'] : []
                ))),
                'segment' => is_array($table['segment'] ?? null)
                    ? array_map(static fn ($value): int => (int) $value, array_values($table['segment']))
                    : null,
            ];
        }
        return $tables;
    }

    /**
     * Tables the reader refused to import because they had no diameter, length
     * or quantity column of their own.
     *
     * @return list<array{header_row:int,missing:list<string>,inferred:list<string>}>
     */
    private static function incompleteTables($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $tables = [];
        foreach (array_slice(array_values($value), 0, 10) as $table) {
            if (!is_array($table)) {
                continue;
            }
            $tables[] = [
                'sheet_index' => (int) ($table['sheet_index'] ?? 0),
                'sheet_name' => self::text($table['sheet_name'] ?? '', 80),
                'header_row' => (int) ($table['header_row'] ?? 0),
                'missing' => array_values(array_filter(array_map(
                    static fn ($field): string => is_string($field) ? self::text($field, 32) : '',
                    is_array($table['missing'] ?? null) ? $table['missing'] : []
                ))),
                'inferred' => array_values(array_filter(array_map(
                    static fn ($field): string => is_string($field) ? self::text($field, 32) : '',
                    is_array($table['inferred'] ?? null) ? $table['inferred'] : []
                ))),
                // What the block does have, so "no quantity column" is not the
                // only thing the operator is told about it.
                'has' => array_values(array_filter(array_map(
                    static fn ($field): string => is_string($field) ? self::text($field, 32) : '',
                    is_array($table['has'] ?? null) ? $table['has'] : []
                ))),
            ];
        }
        return $tables;
    }

    /**
     * Subtotal rows ("SUB TOTAL", "GRAND TOTAL") the reader left out: the
     * sheet's own arithmetic, not bars.
     *
     * @return list<array{source_row:int,label:string,text:string,value:int|null}>
     */
    private static function skippedRows($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $rows = [];
        foreach (array_slice(array_values($value), 0, 50) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                'sheet_index' => (int) ($row['sheet_index'] ?? 0),
                'sheet' => self::text($row['sheet'] ?? '', 80),
                'source_row' => (int) ($row['source_row'] ?? 0),
                'reason' => in_array($row['reason'] ?? '', ['summary', 'repeat', 'note'], true)
                    ? (string) $row['reason']
                    : 'summary',
                'label' => self::text($row['label'] ?? '', 40),
                'text' => self::text($row['text'] ?? '', 120),
                'value' => self::intOrNull($row['value'] ?? null),
            ];
        }
        return $rows;
    }

    /** @return array<string,mixed> */
    private static function duplicates($value): array
    {
        if (!is_array($value)) {
            return ['groups' => 0, 'rows' => 0, 'pieces' => 0, 'details' => []];
        }
        $details = [];
        foreach (array_slice(is_array($value['details'] ?? null) ? array_values($value['details']) : [], 0, 10) as $detail) {
            if (!is_array($detail)) {
                continue;
            }
            $details[] = [
                'source_rows' => array_values(array_map(
                    static fn ($row): int => (int) $row,
                    is_array($detail['source_rows'] ?? null) ? $detail['source_rows'] : []
                )),
                'member_ref' => self::text($detail['member_ref'] ?? '', 120),
                'bar_mark' => self::text($detail['bar_mark'] ?? '', 64),
                'diameter_mm' => self::intOrNull($detail['diameter_mm'] ?? null),
                'length_mm' => self::intOrNull($detail['length_mm'] ?? null),
                'quantity' => self::intOrNull($detail['quantity'] ?? null),
            ];
        }
        return [
            'groups' => (int) ($value['groups'] ?? 0),
            'rows' => (int) ($value['rows'] ?? 0),
            'pieces' => (int) ($value['pieces'] ?? 0),
            'details' => $details,
        ];
    }

    /**
     * Uncertainties stay attached to the import instead of being turned into an
     * error: the preview asks about them inline.
     *
     * @return list<array<string,mixed>>
     */
    private static function attention($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $items = [];
        foreach (array_slice(array_values($value), 0, 10) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $code = self::text($item['code'] ?? '', 40);
            if ($code === '') {
                continue;
            }
            $clean = ['code' => $code, 'kind' => self::text($item['kind'] ?? '', 16)];
            foreach (['field', 'unit', 'header', 'match', 'confidence', 'question'] as $key) {
                if (isset($item[$key]) && is_string($item[$key])) {
                    $clean[$key] = self::text($item[$key], 160);
                }
            }
            if (isset($item['suggested']) && (is_string($item['suggested']) || is_int($item['suggested']))) {
                $clean['suggested'] = self::text((string) $item['suggested'], 8);
            }
            foreach (['rows', 'pieces', 'column', 'table_row', 'checked', 'flagged_rows', 'unread_blocks'] as $key) {
                if (isset($item[$key]) && is_numeric($item[$key])) {
                    $clean[$key] = (int) $item[$key];
                }
            }
            if (isset($item['tables']) && is_numeric($item['tables'])) {
                $clean['tables'] = (int) $item['tables'];
            }
            if (is_array($item['tables'] ?? null)) {
                // table_incomplete: which block, and what it could not supply.
                $clean['tables'] = self::incompleteTables($item['tables']);
            }
            foreach (['fields', 'inferred', 'rivals', 'samples', 'sheets'] as $list) {
                if (is_array($item[$list] ?? null)) {
                    $clean[$list] = array_values(array_filter(array_map(
                        static fn ($entry): string => is_string($entry) ? self::text($entry, 32) : '',
                        $item[$list]
                    )));
                }
            }
            if (is_array($item['candidates'] ?? null)) {
                $clean['candidates'] = array_values(array_map(
                    static fn ($entry): int => (int) $entry,
                    array_filter($item['candidates'], 'is_numeric')
                ));
            }
            if (is_array($item['alternatives'] ?? null)) {
                $clean['alternatives'] = self::alternatives($item['alternatives']);
            }
            if (is_array($item['options'] ?? null)) {
                // Two shapes of option: a column to choose (column questions) and a
                // named answer to give ("plan the rest of the schedule"). A named
                // answer keeps its value; a column keeps its column.
                $clean['options'] = self::hasNamedOptions($item['options'])
                    ? self::namedOptions($item['options'])
                    : self::alternatives($item['options']);
            }
            if (is_array($item['borrowed'] ?? null)) {
                $clean['borrowed'] = self::borrowedHeadings($item['borrowed']);
            }
            if (is_array($item['figures'] ?? null)) {
                // The totals check travels with the note that reports it: "3 totals
                // checked" is only true if the figures survived the pass-through, and
                // a count of zero is what a dropped list looks like on screen.
                $clean['figures'] = self::totalsFigures($item['figures']);
            }
            if (is_array($item['details'] ?? null)) {
                $clean['details'] = in_array($code, ['summary_rows_skipped', 'note_rows_skipped'], true)
                    ? self::skippedRows($item['details'])
                    : self::repeatDetails($item['details']);
            }
            $items[] = $clean;
        }
        return $items;
    }

    /**
     * The figures a totals note is about: each one a number the sheet printed, the
     * number read in its place, and which sum it was.
     *
     * @param array<mixed> $value
     * @return list<array<string,mixed>>
     */
    private static function totalsFigures(array $value): array
    {
        $figures = [];
        foreach (array_slice(array_values($value), 0, 12) as $figure) {
            if (!is_array($figure)) {
                continue;
            }
            $state = in_array($figure['state'] ?? '', ['agree', 'disagree', 'unchecked'], true)
                ? (string) $figure['state']
                : 'unchecked';
            $figures[] = [
                'sheet_index' => (int) ($figure['sheet_index'] ?? 0),
                'sheet' => self::text($figure['sheet'] ?? '', 80),
                'source_row' => (int) ($figure['source_row'] ?? 0),
                'label' => self::text($figure['label'] ?? '', 60),
                'value' => is_numeric($figure['value'] ?? null) ? (float) $figure['value'] : null,
                'read' => is_numeric($figure['read'] ?? null) ? (float) $figure['read'] : null,
                'diameter_mm' => self::intOrNull($figure['diameter_mm'] ?? null),
                'state' => $state,
                'unit' => self::text($figure['unit'] ?? '', 12),
                'expected_pieces' => is_numeric($figure['expected_pieces'] ?? null)
                    ? (int) $figure['expected_pieces']
                    : 0,
                'expected_length_mm' => is_numeric($figure['expected_length_mm'] ?? null)
                    ? (int) $figure['expected_length_mm']
                    : 0,
                'scope' => self::text($figure['scope'] ?? 'sheet', 16),
                'table_header_row' => is_int($figure['table_header_row'] ?? null)
                    ? $figure['table_header_row']
                    : null,
            ];
        }
        return $figures;
    }

    /**
     * Does this list carry named answers (`value`) rather than columns?
     *
     * @param array<mixed> $value
     */
    private static function hasNamedOptions(array $value): bool
    {
        foreach ($value as $entry) {
            if (is_array($entry) && is_string($entry['value'] ?? null)) {
                return true;
            }
        }
        return false;
    }

    /**
     * A named answer: the value to send back, the words for a person, and the
     * samples that made the question worth asking.
     *
     * @param array<mixed> $value
     * @return list<array{value:string,label:string,sample:string}>
     */
    private static function namedOptions(array $value): array
    {
        $options = [];
        foreach (array_slice(array_values($value), 0, 6) as $entry) {
            if (!is_array($entry) || !is_string($entry['value'] ?? null)) {
                continue;
            }
            $sample = '';
            if (is_string($entry['sample'] ?? null)) {
                $sample = self::text($entry['sample'], 40);
            } elseif (is_array($entry['samples'] ?? null)) {
                $sample = implode(', ', array_slice(array_filter(array_map(
                    static fn ($item): string => is_string($item) ? self::text($item, 24) : '',
                    $entry['samples']
                )), 0, 3));
            }
            $options[] = [
                'value' => self::text($entry['value'], 32),
                'label' => self::text($entry['label'] ?? $entry['value'], 120),
                'sample' => $sample,
            ];
        }
        return $options;
    }

    /**
     * Columns that would also serve the same field: what the operator is choosing
     * between when the reader asks.
     *
     * @return list<array{column:int,header:string,chosen:bool,evidence:float,samples:list<string>,claimed:bool}>
     */
    private static function alternatives($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $alternatives = [];
        foreach (array_slice(array_values($value), 0, 4) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $alternatives[] = [
                'column' => (int) ($entry['column'] ?? 0),
                // The heading travels with the column: a question offering
                // "column E" and "column F" is a question nobody can answer.
                'header' => self::text($entry['header'] ?? '', 64),
                'chosen' => (bool) ($entry['chosen'] ?? false),
                'evidence' => round((float) ($entry['evidence'] ?? 0), 2),
                'samples' => array_values(array_filter(array_map(
                    static fn ($sample): string => is_string($sample) ? self::text($sample, 24) : '',
                    is_array($entry['samples'] ?? null) ? $entry['samples'] : []
                ))),
                'claimed' => (bool) ($entry['claimed'] ?? false),
            ];
        }
        return $alternatives;
    }

    /**
     * A heading read from the block above: which field, which column, and where
     * the heading came from.
     *
     * @return list<array{field:string,column:int,header:string,header_row:int,from_row:int,samples:list<string>}>
     */
    private static function borrowedHeadings($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $entries = [];
        foreach (array_slice(array_values($value), 0, 6) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $entries[] = [
                'field' => self::text($entry['field'] ?? '', 32),
                'column' => (int) ($entry['column'] ?? 0),
                'header' => self::text($entry['header'] ?? '', 64),
                'header_row' => (int) ($entry['header_row'] ?? 0),
                'from_row' => (int) ($entry['from_row'] ?? 0),
                'samples' => array_values(array_filter(array_map(
                    static fn ($sample): string => is_string($sample) ? self::text($sample, 24) : '',
                    is_array($entry['samples'] ?? null) ? $entry['samples'] : []
                ))),
            ];
        }
        return $entries;
    }

    /**
     * The same bar read from more than one worksheet.
     *
     * @return list<array{member_ref:string,bar_mark:string,diameter_mm:int|null,length_mm:int|null,quantity:int|null,sheets:list<string>,source_rows:list<int>}>
     */
    private static function repeatDetails($value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $details = [];
        foreach (array_slice(array_values($value), 0, 10) as $detail) {
            if (!is_array($detail)) {
                continue;
            }
            $details[] = [
                'member_ref' => self::text($detail['member_ref'] ?? '', 120),
                'bar_mark' => self::text($detail['bar_mark'] ?? '', 64),
                'diameter_mm' => self::intOrNull($detail['diameter_mm'] ?? null),
                'length_mm' => self::intOrNull($detail['length_mm'] ?? null),
                'quantity' => self::intOrNull($detail['quantity'] ?? null),
                'sheets' => array_values(array_filter(array_map(
                    static fn ($sheet): string => is_string($sheet) ? self::text($sheet, 80) : '',
                    is_array($detail['sheets'] ?? null) ? $detail['sheets'] : []
                ))),
                'source_rows' => array_values(array_map(
                    static fn ($row): int => (int) $row,
                    is_array($detail['source_rows'] ?? null) ? $detail['source_rows'] : []
                )),
            ];
        }
        return $details;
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
            $detail = is_array($payload['error']['detail'] ?? null) ? $payload['error']['detail'] : [];
            throw new ImportException(self::catalogueCode($code), $message, [
                'reader_code' => $code,
                'missing' => array_values(array_filter(array_map(
                    static fn ($field): string => is_string($field) ? self::text($field, 32) : '',
                    is_array($detail['missing'] ?? null) ? $detail['missing'] : []
                ))),
                'found' => self::columns($detail['found'] ?? []),
            ]);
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
            // Our own cutting plan, uploaded by mistake: the operator needs the
            // sentence that says so, not "this file could not be read".
            'not_a_schedule' => 'E1010',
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
        if (trim($result->stdout) === '') {
            // Zero output and a zero exit is not "garbage JSON": it means the
            // command ran nothing at all (a missing `__main__`, a wrong module
            // path). Saying so is the difference between a one-minute fix and a
            // hunt through the reader.
            return 'The schedule reader printed nothing. Check that '
                . '"python -m optimizer.bbs" runs from the application folder.';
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
                'source_row' => (int) ($problem['source_row'] ?? 0),
                'sheet_index' => (int) ($problem['sheet_index'] ?? 0),
                'sheet_name' => self::text($problem['sheet_name'] ?? $problem['sheet'] ?? '', 80),
                'source' => in_array($problem['source'] ?? 'reader', ['reader', 'validator'], true)
                    ? (string) ($problem['source'] ?? 'reader')
                    : 'reader',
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
