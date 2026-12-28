<?php

declare(strict_types=1);

use App\Spreadsheet\CuttingPlanWorkbook;
use App\Spreadsheet\Palette;
use Tests\Assert;

require_once __DIR__ . '/Support/Fakes.php';
require_once __DIR__ . '/Support/Archive.php';

use function Tests\Support\entries;
use function Tests\Support\plan;

return [
    'the workbook has the three sheets a foreman needs' => static function (): void {
        $book = entries(CuttingPlanWorkbook::build(plan('12m')));

        $workbook = $book['xl/workbook.xml'];
        Assert::contains('<sheet name="Summary"', $workbook);
        Assert::contains('<sheet name="Cutting plan"', $workbook);
        Assert::contains('<sheet name="Offcuts"', $workbook);
        Assert::contains('/xl/worksheets/sheet3.xml', $book['[Content_Types].xml']);
    },

    'the summary answers "how many bars" with the verified numbers' => static function (): void {
        $summary = entries(CuttingPlanWorkbook::build(plan('12m')))['xl/worksheets/sheet1.xml'];

        Assert::contains('Axumatic RebarCut — cutting plan', $summary);
        Assert::contains('104 pieces → 23 bars of 12 000 mm (Ø12: 16, Ø16: 7) · 94.6 % used', $summary);
        Assert::contains('<v>23</v>', $summary);
        Assert::contains('<v>94.63</v>', $summary);
        Assert::contains('<v>284.3</v>', $summary);
        Assert::contains('PROVEN_OPTIMAL', $summary);
        // The waste table balances: 276 000 mm of bar bought for 261 180 mm of pieces.
        Assert::contains('<v>276000</v>', $summary);
        Assert::contains('<v>261180</v>', $summary);
        Assert::contains('Where the steel goes', $summary);
    },

    'the cutting plan has one row per stock bar and a drawn strip beside it' => static function (): void {
        $sheet = entries(CuttingPlanWorkbook::build(plan('12m')))['xl/worksheets/sheet2.xml'];

        // One row per stock bar: each carries exactly one offcut class cell.
        Assert::same(
            23,
            substr_count($sheet, '>reusable</t>') + substr_count($sheet, '>scrap</t>'),
            'expected one row per stock bar'
        );
        Assert::contains('2350 + 2350 + 2350 + 2350', $sheet);
        Assert::contains('3035 + 3035 + 2435 + 2435', $sheet);
        Assert::contains('reusable', $sheet);
        Assert::contains('scrap', $sheet);

        // The first bar row carries six data cells and then the drawn bar.
        $strip = 7 + CuttingPlanWorkbook::STRIP_CELLS - 1;
        $first = '<c r="G6"';
        $last = '<c r="' . \App\Spreadsheet\Xlsx::column($strip - 1) . '6"';
        Assert::contains($first, $sheet);
        Assert::contains($last, $sheet);

        Assert::contains('<v>9400</v>', $sheet);   // cut total of bar 1
        Assert::contains('<v>2560</v>', $sheet);   // its remainder
    },

    'the drawn bar uses the plan palette, not arbitrary colours' => static function (): void {
        $book = entries(CuttingPlanWorkbook::build(plan('12m')));
        $styles = $book['xl/styles.xml'];

        Assert::contains('rgb="FF2B4CFF"', $styles);   // first cut length
        Assert::contains('rgb="FF0F9D8A"', $styles);   // second cut length
        Assert::contains('rgb="FFB9EBDD"', $styles);   // reusable offcut
        Assert::contains('rgb="FFF7C9C9"', $styles);   // scrap
    },

    'the offcut sheet groups remainders and says what is worth keeping' => static function (): void {
        $sheet = entries(CuttingPlanWorkbook::build(plan('12m')))['xl/worksheets/sheet3.xml'];

        Assert::contains('Offcuts and scrap', $sheet);
        Assert::contains('<v>2560</v>', $sheet);   // the one reusable Ø12 offcut
        Assert::contains('<v>1020</v>', $sheet);   // six reusable Ø16 offcuts
        Assert::contains('Worth keeping', $sheet);
        Assert::contains('metres back into stock', $sheet);
    },

    'a strip is proportional and keeps the trim, pieces and remainder in order' => static function (): void {
        $lengths = [
            6000 => ['length' => 6000, 'colour' => Palette::piece(0)],
            3000 => ['length' => 3000, 'colour' => Palette::piece(1)],
        ];
        $bar = ['pieces_mm' => [6000, 3000], 'remainder_mm' => 2975, 'reusable' => true];

        $cells = CuttingPlanWorkbook::strip($bar, 12000, 20, 5, $lengths);

        Assert::same(CuttingPlanWorkbook::STRIP_CELLS, count($cells));
        $colours = array_column($cells, 'colour');
        $counts = array_count_values($colours);

        // 6000/12000 = half the bar, 3000/12000 = a quarter, and the rest is the
        // reusable offcut. Trim and kerf are 25 mm together — below one cell.
        Assert::same(24, $counts[Palette::piece(0)] ?? 0);
        Assert::same(12, $counts[Palette::piece(1)] ?? 0);
        Assert::same(12, $counts[Palette::REUSABLE] ?? 0);
    },

    'scrap is drawn differently from a reusable offcut' => static function (): void {
        $lengths = [6000 => ['length' => 6000, 'colour' => Palette::piece(0)]];
        $bar = ['pieces_mm' => [6000], 'remainder_mm' => 5975, 'reusable' => false];

        $cells = CuttingPlanWorkbook::strip($bar, 12000, 20, 5, $lengths);
        $counts = array_count_values(array_column($cells, 'colour'));

        Assert::same(24, $counts[Palette::piece(0)] ?? 0);
        Assert::same(24, $counts[Palette::SCRAP] ?? 0);
    },

    'a bar that fills the stock leaves no remainder in the drawing' => static function (): void {
        $lengths = [5990 => ['length' => 5990, 'colour' => Palette::piece(0)]];
        $bar = ['pieces_mm' => [5990, 5990], 'remainder_mm' => 0, 'reusable' => false];

        $cells = CuttingPlanWorkbook::strip($bar, 12000, 20, 5, $lengths);
        $colours = array_column($cells, 'colour');

        Assert::false(in_array(Palette::SCRAP, $colours, true), 'no scrap cell when nothing is left over');
        Assert::false(in_array(Palette::REUSABLE, $colours, true), 'no offcut cell when nothing is left over');
        Assert::true(in_array(Palette::piece(0), $colours, true), 'the pieces must still be drawn');
    },
];
