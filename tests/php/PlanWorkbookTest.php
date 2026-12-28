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

    'the summary reads as a report: banner, answer line, then four figures' => static function (): void {
        $summary = entries(CuttingPlanWorkbook::build(plan('12m')))['xl/worksheets/sheet1.xml'];

        // Header band: brand kicker, title, then the context line.
        Assert::contains('AXUMATIC REBARCUT', $summary);
        Assert::contains('>Cutting plan<', $summary);
        Assert::contains('12000 mm stock', $summary);

        // The answer comes before any table does.
        $answer = '104 pieces → 23 bars of 12 000 mm (Ø12: 16, Ø16: 7) · 94.6 % used';
        Assert::contains($answer, $summary);
        Assert::true(
            strpos($summary, $answer) < strpos($summary, 'BY DIAMETER'),
            'the answer must be above the tables'
        );

        // The four KPI figures, right after the answer.
        Assert::contains('Bars to buy', $summary);
        Assert::contains('Steel utilisation', $summary);
        Assert::contains('<v>23</v>', $summary);
        Assert::contains('<v>0.9463</v>', $summary);
        Assert::contains('<v>10.9</v>', $summary);      // 10 900 mm reusable, in metres
        Assert::contains('<v>284.3</v>', $summary);     // nominal mass, kg

        // The waste table balances: 276 000 mm of bar bought for 261 180 mm cut.
        Assert::contains('<v>276000</v>', $summary);
        Assert::contains('<v>261180</v>', $summary);
        Assert::contains('WHERE THE STEEL GOES', $summary);

        // Machine labels are translated for a reader: no PROVEN_OPTIMAL on the page.
        Assert::contains('proven optimal', $summary);
        Assert::false(strpos($summary, 'PROVEN_OPTIMAL') !== false, 'raw optimisation labels must not reach the report');
    },

    'the summary is a sectioned report rather than a grid of cells' => static function (): void {
        $book = entries(CuttingPlanWorkbook::build(plan('12m')));
        $summary = $book['xl/worksheets/sheet1.xml'];

        // Section headings, each with a hairline rule under it.
        foreach (['THE ORDER', 'BY DIAMETER', 'WHERE THE STEEL GOES', 'COLOUR KEY'] as $heading) {
            Assert::contains('>' . $heading . '<', $summary);
        }

        // No filter arrows and no gridlines: those are what made the old sheet
        // look like a spreadsheet rather than a report.
        Assert::false(strpos($summary, '<autoFilter') !== false, 'the summary must not carry an autofilter');
        Assert::contains('showGridLines="0"', $summary);

        // The header band is a filled block, not a single bold cell.
        Assert::contains('rgb="FF0A1020"', $book['xl/styles.xml']);

        // The verification ledger is three named levels, not one blanket claim.
        Assert::contains('WHAT IS VERIFIED — AND WHAT IS NOT', $summary);
        foreach (['Calculation', 'Optimisation', 'Engineering input'] as $level) {
            Assert::contains('>' . $level . '<', $summary);
        }
        Assert::contains('>CHECKED<', $summary);
        Assert::contains('>PROVEN<', $summary);
        Assert::contains('>YOUR CHECK<', $summary);
    },

    'the summary shows the mass bought as well as the mass cut' => static function (): void {
        $summary = entries(CuttingPlanWorkbook::build(plan('12m')))['xl/worksheets/sheet1.xml'];

        // Card: what is ordered, not what comes off the saw.
        Assert::contains('>Steel bought<', $summary);
        Assert::contains('<v>303.4</v>', $summary);

        // The reconciliation: per diameter, kg/m, pieces, bought, left over.
        Assert::contains('MATERIAL MASS', $summary);
        Assert::contains('>kg/m<', $summary);
        Assert::contains('>Pieces (kg)<', $summary);
        Assert::contains('>Bought (kg)<', $summary);
        Assert::contains('>Left over (kg)<', $summary);
        Assert::contains('<v>0.888889</v>', $summary);   // d²/162 for Ø12
        Assert::contains('<v>1.580247</v>', $summary);   // d²/162 for Ø16
        Assert::contains('<v>170.7</v>', $summary);      // bought Ø12
        Assert::contains('<v>132.7</v>', $summary);      // bought Ø16
        Assert::contains('<v>284.3</v>', $summary);      // cut, total
        Assert::contains('<v>19.1</v>', $summary);       // the difference
        Assert::contains('303.4 kg is bought and 284.3 kg is cut', $summary);
    },

    'only the first sheet claims the default tab, and each sheet prints landscape or portrait' => static function (): void {
        $book = entries(CuttingPlanWorkbook::build(plan('12m')));

        Assert::same(1, substr_count($book['xl/worksheets/sheet1.xml'], 'tabSelected="1"'));
        Assert::false(strpos($book['xl/worksheets/sheet2.xml'], 'tabSelected') !== false, 'only one tab may be selected');
        Assert::false(strpos($book['xl/worksheets/sheet3.xml'], 'tabSelected') !== false, 'only one tab may be selected');

        // The cutting plan is wide (48 strip cells) so it prints landscape and is
        // fitted to one page wide; the two narrow sheets stay portrait.
        Assert::contains('orientation="landscape"', $book['xl/worksheets/sheet2.xml']);
        Assert::contains('orientation="portrait"', $book['xl/worksheets/sheet1.xml']);
        Assert::contains('orientation="portrait"', $book['xl/worksheets/sheet3.xml']);
        Assert::contains('fitToWidth="1"', $book['xl/worksheets/sheet2.xml']);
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
        // Row 8 is the first bar: banner (1-3), note, spacer, group title, header.
        $strip = 7 + CuttingPlanWorkbook::STRIP_CELLS - 1;
        $first = '<c r="G8"';
        $last = '<c r="' . \App\Spreadsheet\Xlsx::column($strip - 1) . '8"';
        Assert::contains($first, $sheet);
        Assert::contains($last, $sheet);

        Assert::contains('<v>9400</v>', $sheet);   // cut total of bar 1
        Assert::contains('<v>2560</v>', $sheet);   // its remainder

        // The drawing is labelled with the scale it is drawn at.
        Assert::contains('drawn to scale', $sheet);
    },

    'the drawn bar marks every cut, so equal pieces do not merge into one block' => static function (): void {
        $book = entries(CuttingPlanWorkbook::build(plan('12m')));
        $sheet = $book['xl/worksheets/sheet2.xml'];

        // A white right edge is the cut mark; it appears in the border table.
        Assert::same(
            1,
            substr_count($book['xl/styles.xml'], '<right style="thin"><color rgb="FFFFFFFF"/>'),
            'exactly one white right-edge border is defined'
        );

        // Bar 1 is four equal 2350 pieces: without cut marks it would be a solid
        // block, so its strip must carry three interior marks plus the end.
        $lengths = [2350 => ['length' => 2350, 'colour' => Palette::piece(0)]];
        $bar = ['pieces_mm' => [2350, 2350, 2350, 2350], 'remainder_mm' => 2560, 'reusable' => true];
        $cells = CuttingPlanWorkbook::strip($bar, 12000, 20, 5, $lengths);

        $pieces = array_column($cells, 'piece');
        Assert::same(4, count(array_unique(array_filter($pieces, static fn (int $p): bool => $p >= 0))), 'four pieces must stay distinguishable');
        Assert::contains('>reusable<', $sheet);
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
        // What to keep and what to throw away, with the totals per diameter.
        Assert::contains('back to the rack', $sheet);
        Assert::contains('too short to reuse', $sheet);
        Assert::contains('reusable · keep', $sheet);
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
