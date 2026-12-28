<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Reads a Bar Bending Schedule file.
 *
 * The shipped implementation shells out to optimizer/bbs.py; tests use a
 * recorded implementation. Everything a reader returns is treated as untrusted
 * input by RowValidator (docs/SYSTEM-DESIGN.md §5).
 */
interface BbsReader
{
    /**
     * Sheets, detected header and a few sample rows — what the mapping screen
     * needs before the user commits to anything.
     *
     * @return array{format:string,sheets:list<array<string,mixed>>}
     *
     * @throws ImportException
     */
    public function inspect(string $path): array;

    /**
     * Rows of one sheet, normalised to millimetres and integers.
     *
     * @param array<string,int> $mapping column overrides, field => column index
     * @return array{sheet:array<string,mixed>,header:array<string,mixed>,units:array<string,string>,rows:list<array<string,mixed>>,stats:array<string,int>}
     *
     * @throws ImportException
     */
    public function parse(
        string $path,
        int $sheetIndex = 0,
        array $mapping = [],
        string $defaultGrade = '',
        string $lengthUnit = 'mm',
    ): array;
}
