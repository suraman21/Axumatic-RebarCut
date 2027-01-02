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

    /**
     * Rectangles drawn over the cells — the bar layout, one shape per cut.
     *
     * A drawn bar is *not* a row of filled cells: cells snap to the column grid,
     * so a 2 350 mm piece and a 2 560 mm offcut can land on the same number of
     * cells and the picture stops being proportional. A shape has an exact EMU
     * width and keeps its own outline in standard OOXML. Independent package
     * readers verify the shapes; visual rendering in each spreadsheet app is a
     * separate check.
     *
     * @var list<array{row:int,col:int,x:int,y:int,w:int,h:int,fill:string,name:string}>
     */
    private array $shapes = [];

    private int $mergeBottom = 0;
    private int $mergeRight = 0;

    private int $freezeRows = 0;
    private int $freezeCols = 0;
    private ?string $filter = null;
    /**
     * Gridlines on by default. A workbook is a spreadsheet before it is a
     * report: turn the grid off and every gap between two tables becomes a white
     * hole the reader has to interpret. The design keeps them, so we do too.
     */
    private bool $gridlines = true;
    private bool $defaultTab = false;
    private int $zoom = 100;

    /** The white hairline round a shape: 1.4 px, the width the design uses. */
    private const SHAPE_EDGE = 13335;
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
            // An empty cell still carries its style so the table grid and
            // report bands survive; drawn bars are separate OOXML shapes.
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

    /**
     * Draw a rectangle whose top-left corner sits `$x` EMU into column `$col` and
     * `$y` EMU below the top of row `$row`, `$w` × `$h` EMU in size.
     *
     * 1 EMU is 1/914 400 inch; a character is about 7 px and a px is 9 525 EMU,
     * which is the arithmetic the caller uses. Row and column are 1-based here,
     * as everywhere else in this class.
     */
    public function rect(int $row, int $col, int $x, int $y, int $w, int $h, string $fill, string $name = ''): self
    {
        $this->shapes[] = [
            'row' => $row,
            'col' => $col,
            'x' => $x,
            'y' => $y,
            'w' => $w,
            'h' => $h,
            'fill' => $fill,
            'name' => $name,
        ];
        $this->mergeBottom = max($this->mergeBottom, $row);
        $this->mergeRight = max($this->mergeRight, $col);

        return $this;
    }

    public function hasShapes(): bool
    {
        return $this->shapes !== [];
    }

    /**
     * The drawing part for this sheet: one anchored rectangle per shape, in the
     * order they were added, each with a white hairline so two pieces of the
     * same length still read as two pieces.
     */
    public function drawingXml(): string
    {
        $xml = Xlsx::declaration()
            . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">';

        foreach ($this->shapes as $index => $shape) {
            $id = $index + 1;
            $name = $shape['name'] === '' ? 'Rect ' . $id : $shape['name'];
            $xml .= '<xdr:oneCellAnchor>'
                . '<xdr:from><xdr:col>' . ($shape['col'] - 1) . '</xdr:col><xdr:colOff>' . $shape['x'] . '</xdr:colOff>'
                . '<xdr:row>' . ($shape['row'] - 1) . '</xdr:row><xdr:rowOff>' . $shape['y'] . '</xdr:rowOff></xdr:from>'
                . '<xdr:ext cx="' . $shape['w'] . '" cy="' . $shape['h'] . '"/>'
                . '<xdr:sp><xdr:nvSpPr>'
                . '<xdr:cNvPr id="' . $id . '" name="' . Xlsx::escape($name) . '"/>'
                . '<xdr:cNvSpPr><a:spLocks noGrp="1"/></xdr:cNvSpPr>'
                . '</xdr:nvSpPr><xdr:spPr>'
                . '<a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $shape['w'] . '" cy="' . $shape['h'] . '"/></a:xfrm>'
                . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom>'
                . '<a:solidFill><a:srgbClr val="' . substr($shape['fill'], -6) . '"/></a:solidFill>'
                . '<a:ln w="' . self::SHAPE_EDGE . '"><a:solidFill><a:srgbClr val="FFFFFF"/></a:solidFill>'
                . '<a:prstDash val="solid"/></a:ln>'
                . '</xdr:spPr></xdr:sp><xdr:clientData/>'
                . '</xdr:oneCellAnchor>';
        }

        return $xml . '</xdr:wsDr>';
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
            . '<pageSetup orientation="' . $this->orientation . '" fitToWidth="1" fitToHeight="0" paperSize="' . $this->paperSize . '"/>';

        // After pageSetup: that is where the schema puts <drawing>, and Excel is
        // strict about the order of a worksheet's children.
        if ($this->shapes !== []) {
            $xml .= '<drawing r:id="rId1" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"/>';
        }

        $xml .= '</worksheet>';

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
