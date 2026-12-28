<?php

declare(strict_types=1);

namespace App\Spreadsheet;

/**
 * The colours a cut length is drawn in.
 *
 * One palette, used by the workbook strip and mirrored in the web UI
 * (`resources/lib/palette.ts`) so a length is the same colour on screen and on
 * paper. Ordered so that adjacent entries stay distinguishable in greyscale and
 * for the most common colour-vision deficiencies; the strip never relies on
 * colour alone — the cuts column names every length.
 */
final class Palette
{
    /** @var list<string> */
    public const PIECES = [
        '#2B4CFF', // brand blue
        '#FF6A2B', // molten orange
        '#0F9D8A', // teal
        '#8A4FFF', // violet
        '#C2185B', // raspberry
        '#1565C0', // deep blue
        '#7CB342', // leaf
        '#EF6C00', // amber
        '#00838F', // dark teal
        '#6A1B9A', // purple
        '#5D4037', // brown
        '#546E7A', // slate
    ];

    public const TRIM = '#D9DEEA';
    public const REUSABLE = '#B9EBDD';
    public const SCRAP = '#F7C9C9';
    public const HEADER = '#EEF1F8';
    public const BRAND_SOFT = '#EEF1FF';
    public const INK = '#0A1020';
    public const MUTED = '#5A6580';
    public const BRAND = '#2B4CFF';
    public const BRAND_INK = '#1B34C4';

    /** Verification ledger: checked reads calm, "your check" reads as a warning. */
    public const GOOD = '#0B7D6E';
    public const ATTENTION = '#B45309';

    public static function piece(int $index): string
    {
        return self::PIECES[$index % count(self::PIECES)];
    }
}
