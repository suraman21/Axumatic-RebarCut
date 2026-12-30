<?php

declare(strict_types=1);

namespace App\Spreadsheet;

/**
 * The workbook's style table, built on demand and de-duplicated by value.
 *
 * A caller describes a cell the way it reads — bold, brand fill, right aligned,
 * two decimals — and gets back an index into `cellXfs`. Identical descriptions
 * share one entry, which keeps `styles.xml` small even though a cutting plan
 * paints dozens of coloured cells.
 */
final class StyleBook
{
    public const BORDER_LINE = 'FFCADAD2';

    /**
     * The workbook's own typeface. Aptos is Excel 2024's default, so a reader
     * who has it sees the sheet exactly as it was designed; a reader who does
     * not gets their system substitute, which is what any .xlsx does.
     */
    public const FONT = 'Aptos';

    /** The display cut, used for the big numbers and the sheet titles only. */
    public const FONT_DISPLAY = 'Aptos Display';

    /** White separator: it reads as a cut mark inside a coloured bar strip. */
    public const SEPARATOR = 'FFFFFFFF';

    /** @var list<array<string,mixed>> */
    private array $fonts = [[]];

    /** @var list<array<string,mixed>> */
    private array $fills = [['type' => 'none'], ['type' => 'gray125']];

    /** @var list<array<string,mixed>> */
    private array $borders = [[]];

    /** @var array<string,int> format code => numFmtId */
    private array $numFmts = [
        '0' => 1,
        '0.00' => 2,
        '#,##0' => 3,
        '#,##0.00' => 4,
        '0%' => 9,
        '0.00%' => 10,
    ];

    /** @var array<string,int> */
    private array $xfIndex = [];

    /** @var list<array{font:int,fill:int,border:int,numFmt:int,alignment:?array<string,string>}> */
    private array $xfs = [];

    private int $nextNumFmtId = 164;

    public function __construct()
    {
        $this->index([]); // style 0 is the plain default
    }

    /**
     * The style index for a description. Supported keys:
     * `bold`, `italic`, `size`, `color`, `fill`, `font` (a typeface name),
     * `border` (`all|bottom|right`), `borderColor`,
     * `align` (`left|center|right`), `valign` (`top|center|bottom`),
     * `wrap` (bool), `numFmt` (a format code), `indent`.
     *
     * @param array<string,mixed> $style
     */
    public function index(array $style): int
    {
        $normal = [
            'bold' => (bool) ($style['bold'] ?? false),
            'italic' => (bool) ($style['italic'] ?? false),
            'size' => (float) ($style['size'] ?? 11),
            'font' => (string) ($style['font'] ?? self::FONT),
            'color' => self::colour($style['color'] ?? null),
            'fill' => self::colour($style['fill'] ?? null),
            'border' => (string) ($style['border'] ?? ''),
            'borderColor' => self::colour($style['borderColor'] ?? null) ?? '',
            'align' => (string) ($style['align'] ?? ''),
            'valign' => (string) ($style['valign'] ?? ''),
            'wrap' => (bool) ($style['wrap'] ?? false),
            'numFmt' => (string) ($style['numFmt'] ?? ''),
            'indent' => (int) ($style['indent'] ?? 0),
        ];

        $key = json_encode($normal, JSON_THROW_ON_ERROR);
        if (isset($this->xfIndex[$key])) {
            return $this->xfIndex[$key];
        }

        $fontId = $this->font($normal);
        $fillId = $this->fill($normal['fill']);
        $borderId = $normal['border'] === '' ? 0 : $this->border($normal['border'], $normal['borderColor']);
        $numFmtId = $this->numFmt($normal['numFmt']);

        $alignment = [];
        if ($normal['align'] !== '') {
            $alignment['horizontal'] = $normal['align'];
        }
        if ($normal['valign'] !== '') {
            $alignment['vertical'] = $normal['valign'];
        }
        if ($normal['wrap']) {
            $alignment['wrapText'] = '1';
        }
        if ($normal['indent'] > 0) {
            $alignment['indent'] = (string) $normal['indent'];
        }

        $this->xfs[] = [
            'font' => $fontId,
            'fill' => $fillId,
            'border' => $borderId,
            'numFmt' => $numFmtId,
            'alignment' => $alignment === [] ? null : $alignment,
        ];

        $index = count($this->xfs) - 1;
        $this->xfIndex[$key] = $index;
        return $index;
    }

    /** @param array<string,mixed> $normal */
    private function font(array $normal): int
    {
        $font = [
            'bold' => $normal['bold'],
            'italic' => $normal['italic'],
            'size' => $normal['size'],
            'font' => $normal['font'],
            'color' => $normal['color'] ?? 'FF233A32',
        ];

        foreach ($this->fonts as $index => $existing) {
            if (($existing['bold'] ?? false) === $font['bold']
                && ($existing['italic'] ?? false) === $font['italic']
                && ($existing['size'] ?? 11.0) === $font['size']
                && ($existing['font'] ?? self::FONT) === $font['font']
                && ($existing['color'] ?? 'FF233A32') === $font['color']
            ) {
                return $index;
            }
        }

        $this->fonts[] = $font;
        return count($this->fonts) - 1;
    }

    private function fill(?string $colour): int
    {
        if ($colour === null) {
            return 0;
        }
        foreach ($this->fills as $index => $existing) {
            if (($existing['type'] ?? '') === 'solid' && ($existing['color'] ?? '') === $colour) {
                return $index;
            }
        }
        $this->fills[] = ['type' => 'solid', 'color' => $colour];
        return count($this->fills) - 1;
    }

    /**
     * Border variants: `all` (a box, which is what makes the sheet's grid read as
     * a table rather than as floating text), `bottom` (a rule under a heading)
     * and `right` (a white separator, used to cut a bar drawing into visible
     * pieces without changing its colours).
     *
     * The colour is part of the identity: one workbook uses a hairline for its
     * tables and a mint line around its KPI cards, and both are still "a box".
     */
    private function border(string $kind, string $colour = ''): int
    {
        if (!in_array($kind, ['all', 'bottom', 'right'], true)) {
            return 0;
        }
        if ($colour === '') {
            $colour = $kind === 'right' ? self::SEPARATOR : self::BORDER_LINE;
        }
        foreach ($this->borders as $index => $existing) {
            if (($existing['type'] ?? '') === $kind && ($existing['colour'] ?? '') === $colour) {
                return $index;
            }
        }
        $this->borders[] = ['type' => $kind, 'colour' => $colour];
        return count($this->borders) - 1;
    }

    private function numFmt(string $code): int
    {
        if ($code === '') {
            return 0;
        }
        if (isset($this->numFmts[$code])) {
            return $this->numFmts[$code];
        }
        $id = $this->nextNumFmtId++;
        $this->numFmts[$code] = $id;
        return $id;
    }

    public function toXml(): string
    {
        $fonts = '';
        foreach ($this->fonts as $font) {
            $fonts .= '<font>'
                . (($font['bold'] ?? false) ? '<b/>' : '')
                . (($font['italic'] ?? false) ? '<i/>' : '')
                . '<sz val="' . self::number($font['size'] ?? 11.0) . '"/>'
                . '<color rgb="' . ($font['color'] ?? 'FF233A32') . '"/>'
                . '<name val="' . Xlsx::escape($font['font'] ?? self::FONT) . '"/>'
                . '<family val="2"/>'
                . '</font>';
        }

        $fills = '';
        foreach ($this->fills as $fill) {
            $fills .= match ($fill['type']) {
                'solid' => '<fill><patternFill patternType="solid"><fgColor rgb="' . $fill['color']
                    . '"/><bgColor indexed="64"/></patternFill></fill>',
                'gray125' => '<fill><patternFill patternType="gray125"/></fill>',
                default => '<fill><patternFill patternType="none"/></fill>',
            };
        }

        $borders = '';
        foreach ($this->borders as $border) {
            $kind = $border['type'] ?? '';
            if ($kind === '') {
                $borders .= '<border><left/><right/><top/><bottom/><diagonal/></border>';
                continue;
            }
            $line = $border['colour'] ?? ($kind === 'right' ? self::SEPARATOR : self::BORDER_LINE);
            $side = static fn (string $name): string => '<' . $name . ' style="thin"><color rgb="'
                . $line . '"/></' . $name . '>';
            $empty = static fn (string $name): string => '<' . $name . '/>';
            $borders .= match ($kind) {
                'bottom' => '<border>' . $empty('left') . $empty('right') . $empty('top') . $side('bottom') . '<diagonal/></border>',
                'right' => '<border>' . $empty('left') . $side('right') . $empty('top') . $empty('bottom') . '<diagonal/></border>',
                default => '<border>' . $side('left') . $side('right') . $side('top') . $side('bottom') . '<diagonal/></border>',
            };
        }

        $custom = '';
        foreach ($this->numFmts as $code => $id) {
            if ($id < 164) {
                continue;
            }
            $custom .= '<numFmt numFmtId="' . $id . '" formatCode="' . Xlsx::escape($code) . '"/>';
        }

        $xfs = '';
        foreach ($this->xfs as $xf) {
            $xfs .= '<xf numFmtId="' . $xf['numFmt'] . '" fontId="' . $xf['font'] . '" fillId="' . $xf['fill']
                . '" borderId="' . $xf['border'] . '" xfId="0"'
                . ($xf['numFmt'] !== 0 ? ' applyNumberFormat="1"' : '')
                . ($xf['font'] !== 0 ? ' applyFont="1"' : '')
                . ($xf['fill'] !== 0 ? ' applyFill="1"' : '')
                . ($xf['border'] !== 0 ? ' applyBorder="1"' : '');
            if ($xf['alignment'] === null) {
                $xfs .= '/>';
                continue;
            }
            $attributes = '';
            foreach ($xf['alignment'] as $name => $value) {
                $attributes .= ' ' . $name . '="' . $value . '"';
            }
            $xfs .= ' applyAlignment="1"><alignment' . $attributes . '/></xf>';
        }

        return Xlsx::declaration()
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="' . substr_count($custom, '<numFmt ') . '">' . $custom . '</numFmts>'
            . '<fonts count="' . count($this->fonts) . '">' . $fonts . '</fonts>'
            . '<fills count="' . count($this->fills) . '">' . $fills . '</fills>'
            . '<borders count="' . count($this->borders) . '">' . $borders . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . count($this->xfs) . '">' . $xfs . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '<dxfs count="0"/>'
            . '<tableStyles count="0"/>'
            . '</styleSheet>';
    }

    /** `#075B4B` or `075B4B` → `FF075B4B`; anything else → null. */
    public static function colour(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $hex = strtoupper(ltrim(trim($value), '#'));
        if (preg_match('/^[0-9A-F]{6}$/', $hex) === 1) {
            return 'FF' . $hex;
        }
        if (preg_match('/^[0-9A-F]{8}$/', $hex) === 1) {
            return $hex;
        }
        return null;
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
