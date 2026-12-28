<?php

declare(strict_types=1);

namespace App\Spreadsheet;

/**
 * One worksheet: cells, merges, widths, heights, a frozen header and an optional
 * autofilter. Rows and columns are addressed 1-based, the way the resulting
 * spreadsheet reads.
 */
final class Sheet
{
    /** @var array<int,array<int,array{value:string|int|float,style:int}>> */
    private array $cells = [];

    /** @var list<string> */
    private array $merges = [];

    /** @var array<int,float> */
    private array $widths = [];

    /** @var array<int,float> */
    private array $heights = [];

    private int $mergeBottom = 0;
    private int $mergeRight = 0;

    private int $freezeRows = 0;
    private int $freezeCols = 0;
    private ?string $filter = null;
    private bool $gridlines = false;
    private bool $defaultTab = false;
    private int $zoom = 100;
    private string $orientation = 'portrait';
    private int $paperSize = 9;

    public function __construct(
        private readonly StyleBook $styles,
        public readonly string $name,
        private readonly int $expectedRows = 0,
        private readonly int $expectedCols = 0,
    ) {
    }

    public function cell(int $row, int $col, string|int|float|null $value, array $style = []): self
    {
        if ($value === null || $value === '') {
            // An empty cell still carries its style: the coloured strip in the
            // cutting plan is built from empty, filled cells.
            $this->cells[$row][$col] = ['value' => '', 'style' => $this->styles->index($style)];
            return $this;
        }

        $this->cells[$row][$col] = [
            'value' => is_int($value) || is_float($value) ? $value : (string) $value,
            'style' => $this->styles->index($style),
        ];

        return $this;
    }

    /**
     * Write a row of values starting at `$col`, with one style for the lot.
     *
     * @param list<string|int|float|null> $values
     */
    public function row(int $row, int $col, array $values, array $style = []): self
    {
        foreach ($values as $offset => $value) {
            $this->cell($row, $col + $offset, $value, $style);
        }
        return $this;
    }

    public function merge(int $top, int $left, int $bottom, int $right): self
    {
        $this->merges[] = Xlsx::column($left - 1) . $top . ':' . Xlsx::column($right - 1) . $bottom;
        $this->mergeBottom = max($this->mergeBottom, $bottom);
        $this->mergeRight = max($this->mergeRight, $right);
        return $this;
    }

    public function width(int $col, float $width): self
    {
        $this->widths[$col] = $width;
        return $this;
    }

    /** @param array<int,float> $widths indexed by 1-based column */
    public function widths(array $widths): self
    {
        foreach ($widths as $col => $width) {
            $this->widths[(int) $col] = (float) $width;
        }
        return $this;
    }

    public function height(int $row, float $height): self
    {
        $this->heights[$row] = $height;
        return $this;
    }

    public function freeze(int $rows, int $cols = 0): self
    {
        $this->freezeRows = $rows;
        $this->freezeCols = $cols;
        return $this;
    }

    public function filter(string $range): self
    {
        $this->filter = $range;
        return $this;
    }

    public function gridlines(bool $show): self
    {
        $this->gridlines = $show;
        return $this;
    }

    /** The tab Excel opens first. Only one sheet may claim it. */
    public function defaultTab(bool $default = true): self
    {
        $this->defaultTab = $default;

        return $this;
    }

    public function zoom(int $percent): self
    {
        $this->zoom = max(50, min(200, $percent));

        return $this;
    }

    /**
     * How the sheet lands on paper: one page wide, as many pages tall as it
     * needs, so a wide cutting plan prints without cutting off the drawings.
     */
    public function printSetup(string $orientation = 'portrait', int $paperSize = 9): self
    {
        $this->orientation = $orientation === 'landscape' ? 'landscape' : 'portrait';
        $this->paperSize = $paperSize;

        return $this;
    }

    public function toXml(): string
    {
        [$maxRow, $maxCol] = $this->bounds();

        $xml = Xlsx::declaration()
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            . '<dimension ref="A1:' . Xlsx::column($maxCol - 1) . $maxRow . '"/>'
            . '<sheetViews><sheetView' . ($this->gridlines ? '' : ' showGridLines="0"')
            . ' workbookViewId="0"' . ($this->defaultTab ? ' tabSelected="1"' : '')
            . ' zoomScale="' . $this->zoom . '">';

        if ($this->freezeRows > 0 || $this->freezeCols > 0) {
            $xml .= '<pane'
                . ($this->freezeCols > 0 ? ' xSplit="' . $this->freezeCols . '"' : '')
                . ($this->freezeRows > 0 ? ' ySplit="' . $this->freezeRows . '"' : '')
                . ' topLeftCell="' . Xlsx::column($this->freezeCols) . ($this->freezeRows + 1) . '"'
                . ' activePane="' . ($this->freezeRows > 0 ? 'bottomRight' : 'topRight') . '"'
                . ' state="frozen"/>';
        }

        $xml .= '</sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/>';

        if ($this->widths !== []) {
            ksort($this->widths);
            $xml .= '<cols>';
            foreach ($this->widths as $col => $width) {
                $xml .= '<col min="' . $col . '" max="' . $col . '" width="' . $width . '" customWidth="1"/>';
            }
            $xml .= '</cols>';
        }

        $xml .= '<sheetData>';
        ksort($this->cells);
        foreach ($this->cells as $row => $columns) {
            ksort($columns);
            $attributes = ' r="' . $row . '"';
            if (isset($this->heights[$row])) {
                $attributes .= ' ht="' . $this->heights[$row] . '" customHeight="1"';
            }
            $xml .= '<row' . $attributes . '>';
            foreach ($columns as $col => $cell) {
                $ref = Xlsx::column($col - 1) . $row;
                $style = $cell['style'] !== 0 ? ' s="' . $cell['style'] . '"' : '';
                if (is_int($cell['value']) || is_float($cell['value'])) {
                    $number = is_int($cell['value'])
                        ? (string) $cell['value']
                        : rtrim(rtrim(number_format($cell['value'], 6, '.', ''), '0'), '.');
                    $xml .= '<c r="' . $ref . '"' . $style . '><v>' . $number . '</v></c>';
                    continue;
                }
                if ($cell['value'] === '') {
                    $xml .= '<c r="' . $ref . '"' . $style . '/>';
                    continue;
                }
                $xml .= '<c r="' . $ref . '"' . $style . ' t="inlineStr"><is><t xml:space="preserve">'
                    . Xlsx::escape($cell['value']) . '</t></is></c>';
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData>';

        if ($this->filter !== null) {
            $xml .= '<autoFilter ref="' . $this->filter . '"/>';
        }

        if ($this->merges !== []) {
            $xml .= '<mergeCells count="' . count($this->merges) . '">';
            foreach ($this->merges as $merge) {
                $xml .= '<mergeCell ref="' . $merge . '"/>';
            }
            $xml .= '</mergeCells>';
        }

        $xml .= '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/>'
            . '<pageSetup orientation="' . $this->orientation . '" fitToWidth="1" fitToHeight="0" paperSize="' . $this->paperSize . '"/>'
            . '</worksheet>';

        return $xml;
    }

    /** @return array{0:int,1:int} the last row and column actually used */
    private function bounds(): array
    {
        $maxRow = max(array_keys($this->cells) ?: [1]);
        $maxCol = 1;
        foreach ($this->cells as $columns) {
            if ($columns !== []) {
                $maxCol = max($maxCol, max(array_keys($columns)));
            }
        }

        return [
            max($maxRow, $this->expectedRows, $this->mergeBottom, 1),
            max($maxCol, $this->expectedCols, $this->mergeRight, 1),
        ];
    }
}
