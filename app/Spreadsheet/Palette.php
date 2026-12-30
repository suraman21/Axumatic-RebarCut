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
        '#315FE8', // cobalt
        '#E98243', // clay orange
        '#159B83', // sea green
        '#8560C7', // violet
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
    /** Offcut swatches on a page: pale, because they sit under text. */
    public const REUSABLE = '#B9EBDD';
    public const SCRAP = '#F7C9C9';
    /**
     * The tail of a *drawn* bar: solid green or solid red. A 15 px run of pale
     * ink on the layout track disappears at print size, and the tail is the one
     * part of the bar that decides whether steel goes back on the rack.
     */
    public const TAIL_REUSABLE = '#239B73';
    public const TAIL_SCRAP = '#E45A52';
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
