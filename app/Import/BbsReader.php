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
     * Rows of every table on one sheet, normalised to millimetres and integers.
     *
     * ``$sheetIndex = null`` lets the reader choose the worksheet that holds the
     * schedule: the import screen no longer asks which sheet it is on.
     * ``$lengthUnit = null`` leaves the unit to the reader's inference; passing
     * one means a human answered the unit question, so it is obeyed.
     *
     * @param array<string,int> $mapping column overrides, field => column index
     * @return array<string,mixed>
     *
     * @throws ImportException
     */
    public function parse(
        string $path,
        ?int $sheetIndex = null,
        array $mapping = [],
        string $defaultGrade = '',
        ?string $lengthUnit = null,
        ?string $dedupe = null,
        ?string $incomplete = null,
    ): array;
}
