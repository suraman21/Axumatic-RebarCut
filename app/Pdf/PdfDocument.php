<?php

declare(strict_types=1);

namespace App\Pdf;

/**
 * A minimal, dependency-free PDF 1.4 writer.
 *
 * Why hand-rolled: Dompdf needs Composer, and `composer install` cannot reach the
 * network on the machine this is deployed to. The workbook already proved the
 * approach (a dependency-free `.xlsx` writer); a report is a much smaller
 * problem than a spreadsheet, so the same bet is safe here.
 *
 * What it can do — all of it that a cutting schedule needs:
 *  - A4 pages, top-left coordinates (the PDF's own origin is bottom-left;
 *    `PdfPage` flips it so layout code reads like a page, not like PostScript);
 *  - the two standard Helvetica faces (F1, F2), so nothing has to be embedded;
 *  - filled rectangles and hairlines, which is how the bars are drawn;
 *  - WinAnsi text, so `Ø` and `·` survive without a font file.
 *
 * What it deliberately does not do: compression, transparency, images, links,
 * forms. Streams are written uncompressed, which makes a broken file readable in
 * a text editor and makes the tests able to assert the actual operators.
 */
final class PdfDocument
{
    public const A4_WIDTH = 595.28;
    public const A4_HEIGHT = 841.89;

    /** @var list<PdfPage> */
    private array $pages = [];

    private string $title = 'Axumatic RebarCut';
    private string $author = 'Axumatic RebarCut';

    /**
     * Fixed document stamp. A report is not a build artefact: the same plan must
     * produce the same file (P3-05), so this never defaults to "now" unless the
     * caller asks for it.
     */
    private string $created = 'D:20260101000000Z';

    public function __construct(
        private readonly float $width = self::A4_WIDTH,
        private readonly float $height = self::A4_HEIGHT,
    ) {
    }

    public function title(string $title): self
    {
        $this->title = $title;
        return $this;
    }

    /** Stamp the file with the moment the plan was made, not the export. */
    public function createdAt(string $iso): self
    {
        $timestamp = strtotime($iso);
        if ($timestamp !== false) {
            $this->created = 'D:' . gmdate('YmdHis', $timestamp) . 'Z';
        }
        return $this;
    }

    public function width(): float
    {
        return $this->width;
    }

    public function height(): float
    {
        return $this->height;
    }

    public function addPage(): PdfPage
    {
        $page = new PdfPage($this, $this->width, $this->height);
        $this->pages[] = $page;
        return $page;
    }

    /** @return list<PdfPage> */
    public function pages(): array
    {
        return $this->pages;
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    public function bytes(): string
    {
        if ($this->pages === []) {
            $this->addPage();
        }

        // Object layout, fixed so the output is byte-stable:
        //   1 catalog · 2 pages tree · 3 Helvetica · 4 Helvetica-Bold · 5 info
        //   then per page: page object, contents stream
        $contents = [];
        $objects = [];

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects[5] = sprintf(
            '<< /Title %s /Author %s /Creator (Axumatic RebarCut) /Producer (Axumatic RebarCut) /CreationDate (%s) /ModDate (%s) >>',
            self::utf16Text($this->title),
            self::utf16Text($this->author),
            $this->created,
            $this->created
        );

        $kids = [];
        $next = 6;
        foreach ($this->pages as $page) {
            $pageObject = $next;
            $contentObject = $next + 1;
            $next += 2;

            $kids[] = $pageObject . ' 0 R';
            $stream = $page->content();
            $objects[$pageObject] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                $this->width,
                $this->height,
                $contentObject
            );
            $objects[$contentObject] = sprintf(
                "<< /Length %d >>\nstream\n%s\nendstream",
                strlen($stream),
                $stream
            );
            $contents[] = $stream;
        }

        ksort($objects);
        $objects[2] = sprintf('<< /Type /Pages /Count %d /Kids [%s] >>', count($kids), implode(' ', $kids));

        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($out);
            $out .= $number . " 0 obj\n" . $body . "\nendobj\n";
        }

        $xref = strlen($out);
        $count = count($objects) + 1;
        $out .= "xref\n0 " . $count . "\n0000000000 65535 f \n";
        for ($number = 1; $number < $count; $number++) {
            $out .= sprintf("%010d 00000 n \n", $offsets[$number]);
        }
        $out .= sprintf(
            "trailer\n<< /Size %d /Root 1 0 R /Info 5 0 R >>\nstartxref\n%d\n%%%%EOF\n",
            $count,
            $xref
        );

        return $out;
    }

    /* ------------------------------------------------------------- helpers -- */

    /**
     * Escape a string for a PDF literal, after transcoding it to WinAnsi.
     *
     * The sandbox PHP has neither `mbstring` nor `iconv`, and the hosting account
     * may not either, so the UTF-8 → WinAnsi step is done by hand for the handful
     * of characters a cutting schedule actually uses.
     */
    public static function escapeText(string $text): string
    {
        $winansi = self::toWinAnsi($text);
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $winansi);
    }

    /**
     * A PDF *text string* for the document information dictionary, as
     * UTF-16BE with a byte-order mark and written as a hex string.
     *
     * This is not the same encoding as page text: metadata strings are read as
     * PDFDocEncoding, where 0x97 is "Š" and the em dash is 0x84. Writing WinAnsi
     * bytes into /Title therefore produced a title a reader displayed as
     * "Axumatic RebarCut Š cutting plan". UTF-16BE has no such ambiguity and
     * needs nothing beyond the UTF-8 decoder we already have.
     */
    public static function utf16Text(string $text): string
    {
        $hex = 'FEFF';
        $length = strlen($text);
        for ($index = 0; $index < $length; $index++) {
            $byte = ord($text[$index]);
            if ($byte < 0x80) {
                $hex .= sprintf('%04X', $byte);
                continue;
            }

            $codepoint = self::codepoint($text, $index);
            if ($codepoint === null) {
                // One '?' for the whole malformed run, as `toWinAnsi()` does.
                while ($index + 1 < $length && (ord($text[$index + 1]) & 0xC0) === 0x80) {
                    $index++;
                }
                $codepoint = 0x3F;
            }
            if ($codepoint > 0xFFFF) {
                // Outside the BMP: write the surrogate pair rather than nothing.
                $codepoint -= 0x10000;
                $hex .= sprintf('%04X', 0xD800 | ($codepoint >> 10));
                $hex .= sprintf('%04X', 0xDC00 | ($codepoint & 0x3FF));
                continue;
            }
            $hex .= sprintf('%04X', $codepoint);
        }

        return '<' . $hex . '>';
    }

    /** UTF-8 → WinAnsi bytes. Anything unmappable becomes `?`, never a broken glyph. */
    public static function toWinAnsi(string $text): string
    {
        // Typographic characters a PDF core font has no glyph for in ASCII.
        static $map = [
            0x2013 => 0x96, // – en dash
            0x2014 => 0x97, // — em dash
            0x2018 => 0x91, // ‘
            0x2019 => 0x92, // ’
            0x201C => 0x93, // “
            0x201D => 0x94, // ”
            0x2022 => 0x95, // •
            0x2026 => 0x85, // …
            0x20AC => 0x80, // €
        ];

        $out = '';
        $length = strlen($text);
        for ($index = 0; $index < $length; $index++) {
            $byte = ord($text[$index]);
            if ($byte < 0x80) {
                $out .= $text[$index];
                continue;
            }

            $codepoint = self::codepoint($text, $index);
            if ($codepoint === null) {
                // A truncated or malformed sequence: one '?' for the whole run,
                // never one per stray byte.
                while ($index + 1 < $length && (ord($text[$index + 1]) & 0xC0) === 0x80) {
                    $index++;
                }
                $out .= '?';
                continue;
            }
            if ($codepoint >= 0xA0 && $codepoint <= 0xFF) {
                $out .= chr($codepoint);
                continue;
            }
            if ($codepoint === 0x2192) {
                // The standard fonts have no arrow, so "→" becomes "->" rather
                // than a stray ">" or a missing glyph box.
                $out .= '->';
                continue;
            }
            $out .= isset($map[$codepoint]) ? chr($map[$codepoint]) : '?';
        }

        return $out;
    }

    /**
     * Read one UTF-8 codepoint at `$index`, advancing it past the sequence.
     * Returns null for a malformed sequence.
     */
    private static function codepoint(string $text, int &$index): ?int
    {
        $byte = ord($text[$index]);
        $sequence = match (true) {
            ($byte & 0xE0) === 0xC0 => 2,
            ($byte & 0xF0) === 0xE0 => 3,
            ($byte & 0xF8) === 0xF0 => 4,
            default => 0,
        };
        if ($sequence === 0 || $index + $sequence > strlen($text)) {
            return null;
        }

        $value = $byte & (0xFF >> ($sequence + 1));
        for ($offset = 1; $offset < $sequence; $offset++) {
            $next = ord($text[$index + $offset]);
            if (($next & 0xC0) !== 0x80) {
                return null;
            }
            $value = ($value << 6) | ($next & 0x3F);
        }
        $index += $sequence - 1;

        return $value;
    }

    /**
     * Advance width of a string in points, for Helvetica.
     *
     * The standard AFM widths for printable ASCII; `Ø` is 778 (as wide as `O` in
     * this design). Used only to align text — a fraction of a point either way is
     * invisible, and every number in the document is digits, which are all 556.
     */
    public static function textWidth(string $text, float $size, bool $bold = false): float
    {
        $units = 0;
        $winansi = self::toWinAnsi($text);
        for ($index = 0, $length = strlen($winansi); $index < $length; $index++) {
            $units += self::advance(ord($winansi[$index]));
        }

        // Helvetica-Bold is ~8 % wider on average; good enough for alignment and
        // cheaper than a second 95-entry table nobody will read.
        return $units * $size / 1000 * ($bold ? 1.08 : 1.0);
    }

    private static function advance(int $byte): int
    {
        static $widths = [
            32 => 278, 33 => 278, 34 => 355, 35 => 556, 36 => 556, 37 => 889, 38 => 667, 39 => 191,
            40 => 333, 41 => 333, 42 => 389, 43 => 584, 44 => 278, 45 => 333, 46 => 278, 47 => 278,
            48 => 556, 49 => 556, 50 => 556, 51 => 556, 52 => 556, 53 => 556, 54 => 556, 55 => 556,
            56 => 556, 57 => 556, 58 => 278, 59 => 278, 60 => 584, 61 => 584, 62 => 584, 63 => 556,
            64 => 1015, 65 => 667, 66 => 667, 67 => 722, 68 => 722, 69 => 667, 70 => 611, 71 => 778,
            72 => 722, 73 => 278, 74 => 500, 75 => 667, 76 => 556, 77 => 833, 78 => 722, 79 => 778,
            80 => 667, 81 => 778, 82 => 722, 83 => 667, 84 => 611, 85 => 722, 86 => 667, 87 => 944,
            88 => 667, 89 => 667, 90 => 611, 91 => 278, 92 => 278, 93 => 278, 94 => 469, 95 => 556,
            96 => 333, 97 => 556, 98 => 556, 99 => 500, 100 => 556, 101 => 556, 102 => 278, 103 => 556,
            104 => 556, 105 => 222, 106 => 222, 107 => 500, 108 => 222, 109 => 833, 110 => 556,
            111 => 556, 112 => 556, 113 => 556, 114 => 333, 115 => 500, 116 => 278, 117 => 556,
            118 => 500, 119 => 722, 120 => 500, 121 => 500, 122 => 500, 123 => 334, 124 => 260,
            125 => 334, 126 => 584,
            // WinAnsi extras this document actually uses.
            0xB0 => 400, 0xB7 => 278, 0xD7 => 584, 0xD8 => 778, 0x97 => 1000, 0x96 => 556,
            0x92 => 222, 0x93 => 333, 0x94 => 333, 0x85 => 1000,
        ];

        return $widths[$byte] ?? 556;
    }
}
