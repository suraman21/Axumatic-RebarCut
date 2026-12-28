<?php

declare(strict_types=1);

namespace App\Pdf;

/**
 * One A4 page, addressed from the top-left.
 *
 * Every method takes `$y` as the distance from the **top** edge, which is how a
 * page is laid out and how the workbook code reads. The conversion to the PDF's
 * bottom-left origin happens in one place (`flip()`), so a layout mistake shows
 * up as an obvious vertical offset rather than as text sprayed off the page.
 *
 * Colours are `[r, g, b]` ints 0-255, matching `Palette`'s hex strings through
 * `self::rgb()`.
 */
final class PdfPage
{
    /** @var list<string> */
    private array $chunks = [];

    public function __construct(
        private readonly PdfDocument $document,
        private readonly float $width,
        private readonly float $height,
    ) {
    }

    public function width(): float
    {
        return $this->width;
    }

    public function height(): float
    {
        return $this->height;
    }

    /**
     * Draw text with its baseline placed `$size * 0.8` below `$y`, so `$y` reads
     * as the top of the line.
     *
     * @param array{size?:float,bold?:bool,colour?:array{0:int,1:int,2:int}} $options
     */
    public function text(float $x, float $y, string $text, array $options = []): self
    {
        if ($text === '') {
            return $this;
        }
        $size = (float) ($options['size'] ?? 9);
        $bold = (bool) ($options['bold'] ?? false);
        $colour = $options['colour'] ?? [10, 16, 32];

        $this->chunks[] = sprintf(
            'BT /%s %.2F Tf %.3F %.3F %.3F rg %.2F %.2F Td (%s) Tj ET',
            $bold ? 'F2' : 'F1',
            $size,
            $colour[0] / 255,
            $colour[1] / 255,
            $colour[2] / 255,
            $x,
            $this->flip($y + $size * 0.8),
            PdfDocument::escapeText($text)
        );

        return $this;
    }

    /** Right-aligned text ending at `$xRight`. */
    public function textRight(float $xRight, float $y, string $text, array $options = []): self
    {
        $options['size'] ??= 9;
        $width = PdfDocument::textWidth($text, (float) $options['size'], (bool) ($options['bold'] ?? false));
        return $this->text($xRight - $width, $y, $text, $options);
    }

    /** Centred text inside `[x, x + width]`. */
    public function textCentre(float $x, float $width, float $y, string $text, array $options = []): self
    {
        $options['size'] ??= 9;
        $textWidth = PdfDocument::textWidth($text, (float) $options['size'], (bool) ($options['bold'] ?? false));
        return $this->text($x + max(0.0, ($width - $textWidth) / 2), $y, $text, $options);
    }

    /**
     * A filled rectangle. `$y` is its top edge, `$height` grows downwards.
     *
     * @param array{0:int,1:int,2:int} $colour
     */
    public function rect(float $x, float $y, float $width, float $height, array $colour): self
    {
        if ($width <= 0 || $height <= 0) {
            return $this;
        }
        $this->chunks[] = sprintf(
            '%.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f',
            $colour[0] / 255,
            $colour[1] / 255,
            $colour[2] / 255,
            $x,
            $this->flip($y + $height),
            $width,
            $height
        );

        return $this;
    }

    /**
     * A hairline, used for section rules and table separators.
     *
     * @param array{0:int,1:int,2:int} $colour
     */
    public function line(float $x1, float $y1, float $x2, float $y2, array $colour = [217, 222, 234], float $widthPt = 0.5): self
    {
        $this->chunks[] = sprintf(
            '%.3F %.3F %.3F RG %.2F w %.2F %.2F m %.2F %.2F l S',
            $colour[0] / 255,
            $colour[1] / 255,
            $colour[2] / 255,
            $widthPt,
            $x1,
            $this->flip($y1),
            $x2,
            $this->flip($y2)
        );

        return $this;
    }

    /** `#RRGGBB` → `[r, g, b]`, so the PDF reuses `Palette` instead of a copy. */
    public static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) !== 6 || !ctype_xdigit($hex)) {
            return [10, 16, 32];
        }
        return [
            (int) hexdec(substr($hex, 0, 2)),
            (int) hexdec(substr($hex, 2, 2)),
            (int) hexdec(substr($hex, 4, 2)),
        ];
    }

    public function content(): string
    {
        return implode("\n", $this->chunks);
    }

    /** PDF counts from the bottom-left; this page counts from the top. */
    private function flip(float $y): float
    {
        return $this->height - $y;
    }
}
