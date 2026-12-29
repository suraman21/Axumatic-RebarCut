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
    'the workbook has the four sheets a foreman needs, in reading order' => static function (): void {
        $book = entries(CuttingPlanWorkbook::build(plan('12m')));

        // Summary → Cutting plan → Patterns → Offcuts: the answer, then the bars,
        // then the runs, then what is left over.
        $workbook = $book['xl/workbook.xml'];
        Assert::contains('<sheet name="Summary"', $workbook);
        Assert::contains('<sheet name="Cutting plan"', $workbook);
        Assert::contains('<sheet name="Patterns"', $workbook);
        Assert::contains('<sheet name="Offcuts"', $workbook);
        foreach ([1, 2, 3, 4] as $index) {
            Assert::contains('/xl/worksheets/sheet' . $index . '.xml', $book['[Content_Types].xml']);
        }
        Assert::true(
            strpos($workbook, 'name="Patterns"') < strpos($workbook, 'name="Offcuts"'),
            'patterns belong beside the cutting plan, before the offcuts'
        );
    },

    'the patterns sheet collapses the bars into distinct runs' => static function (): void {
        $book = entries(CuttingPlanWorkbook::build(plan('12m')));
        $sheet = $book['xl/worksheets/sheet3.xml'];

        // 23 bars, but only a handful of distinct ways to cut one.
        Assert::contains('Cutting patterns', $sheet);
        Assert::contains('5 patterns · 23 bars', $sheet);

        // Repeated lengths collapse into a ×count, as a site cut list is written.
        Assert::contains('>2350 × 5<', $sheet);
        Assert::contains('>3035 × 2 + 2435 × 2<', $sheet);

        // The bar count on this sheet must equal the cutting sheet's bar count:
        // both are the same bars, grouped differently.
        Assert::contains('<v>23</v>', $sheet);
        $cutting = $book['xl/worksheets/sheet2.xml'];
        Assert::same(
            substr_count($cutting, '>reusable</t>') + substr_count($cutting, '>scrap</t>'),
            23,
            'one row per bar on the cutting sheet'
        );

        // Every pattern row is a pattern, not a bar: far fewer rows than bars.
        Assert::same(5, substr_count($sheet, '>Ø12<') + substr_count($sheet, '>Ø16<'));
        Assert::false(strpos($sheet, 'tabSelected') !== false, 'only the summary tab may be selected');
    },

    'the summary reads as a report: banner, answer line, then four figures' => static function (): void {
        $summary = entries(CuttingPlanWorkbook::build(plan('12m')))['xl/worksheets/sheet1.xml'];

        // Header band: brand kicker, title, then the context line.
        Assert::contains('AXUMATIC REBARCUT', $summary);
        Assert::contains('>Cutting plan<', $summary);
        Assert::contains('12 000 mm stock', $summary);

        // The answer comes before any table does.
        $answer = '104 pieces → 23 bars of 12 000 mm (Ø12: 16, Ø16: 7) · 94.6 % used';
        Assert::contains($answer, $summary);
        Assert::true(
            strpos($summary, $answer) < strpos($summary, 'BARS BY DIAMETER'),
            'the answer must be above the tables'
        );

        // The four figures, right after the answer.
        Assert::contains('Bars to buy', $summary);
        Assert::contains('Steel utilisation', $summary);
        Assert::contains('Steel bought', $summary);
        Assert::contains('<v>23</v>', $summary);
        Assert::contains('<v>0.9463</v>', $summary);
        Assert::contains('<v>10.9</v>', $summary);
        Assert::contains('<v>303.4</v>', $summary);

        // Machine labels are translated for a reader: no PROVEN_OPTIMAL on the page.
        Assert::false(strpos($summary, 'PROVEN_OPTIMAL') !== false, 'raw optimisation labels must not reach the report');
    },

    'the summary stays one screen: three blocks and three lines of small print' => static function (): void {
        $summary = entries(CuttingPlanWorkbook::build(plan('12m')))['xl/worksheets/sheet1.xml'];

        // Three blocks, named by their headings.
        foreach (['BARS BY DIAMETER', 'COLOUR KEY'] as $heading) {
            Assert::contains('>' . $heading . '<', $summary);
        }
        Assert::false(strpos($summary, 'THE ORDER') !== false, 'the fact block was folded into the small print');
        Assert::false(strpos($summary, 'MATERIAL MASS') !== false, 'the mass table was folded into one line');
        Assert::false(strpos($summary, 'WHERE THE STEEL GOES') !== false, 'the waste table was folded into the balance line');

        // The small print: balance, rules, and what has and has not been verified.
        Assert::contains('Balance  276.00 m bought = 261.18 m cut', $summary);
        Assert::contains('+ 2.94 m scrap + 0.52 m kerf + 0.46 m trim', $summary);
        Assert::contains('Rules  20 mm end trim · 5 mm saw kerf', $summary);
        Assert::contains('Verified  calculation checked', $summary);
        Assert::contains('Optimisation proven', $summary);
        Assert::contains('Your check', $summary);

        // "Simple" is a property worth holding: the whole Summary fits on one
        // screen. 25 rows is the current design; a table creeping back in
        // pushes it over.
        Assert::true(
            preg_match('/<dimension ref="A1:[A-Z]+(\d+)"\/>/', $summary, $matches) === 1,
            'the sheet must declare its used range'
        );
        Assert::true((int) $matches[1] <= 26, 'the Summary grew to ' . $matches[1] . ' rows; it must stay one screen');

        // No filter arrows and no gridlines.
        Assert::false(strpos($summary, '<autoFilter') !== false, 'the summary must not carry an autofilter');
        Assert::contains('showGridLines="0"', $summary);
    },

    'a schedule with no grade is labelled and warned about in the workbook too' => static function (): void {
        // Same wording as the PDF and the screen (App\Job\PlanText): one
        // sentence, written once, so the three artefacts cannot disagree.
        $plan = plan('12m');
        foreach ($plan['groups'] as $index => $group) {
            $plan['groups'][$index]['grade'] = '';
        }

        $summary = entries(CuttingPlanWorkbook::build($plan))['xl/worksheets/sheet1.xml'];

        Assert::contains('grade not given', $summary);
        Assert::contains('Note  No grade is given for Ø12 and Ø16', $summary);
        Assert::contains('must not be mixed', $summary);

        // The graded fixture says nothing of the sort.
        $graded = entries(CuttingPlanWorkbook::build(plan('12m')))['xl/worksheets/sheet1.xml'];
        Assert::false(strpos($graded, 'No grade is given') !== false);
        Assert::contains('B500BWR', $graded);
    },

    'the summary shows the mass bought as well as the mass cut' => static function (): void {
        $summary = entries(CuttingPlanWorkbook::build(plan('12m')))['xl/worksheets/sheet1.xml'];

        // Card: what is ordered, not what comes off the saw.
        Assert::contains('303.4 kg bought · 284.3 kg of it cut into pieces', $summary);
        Assert::contains('<v>303.4</v>', $summary);
    },

    'only the first sheet claims the default tab, and each sheet prints landscape or portrait' => static function (): void {
        $book = entries(CuttingPlanWorkbook::build(plan('12m')));

        Assert::same(1, substr_count($book['xl/worksheets/sheet1.xml'], 'tabSelected="1"'));
        Assert::false(strpos($book['xl/worksheets/sheet2.xml'], 'tabSelected') !== false, 'only one tab may be selected');
        foreach ([3, 4] as $index) {
            Assert::false(strpos($book['xl/worksheets/sheet' . $index . '.xml'], 'tabSelected') !== false, 'only one tab may be selected');
        }

        // The cutting plan is wide (48 strip cells) so it prints landscape and is
        // fitted to one page wide; the two narrow sheets stay portrait.
        Assert::contains('orientation="landscape"', $book['xl/worksheets/sheet2.xml']);
        Assert::contains('orientation="portrait"', $book['xl/worksheets/sheet1.xml']);
        foreach ([3, 4] as $index) {
            Assert::contains('orientation="portrait"', $book['xl/worksheets/sheet' . $index . '.xml']);
        }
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

        // The drawing is labelled with the scale it is drawn at: the header of
        // the strip column says it is proportional, so a reader knows a long
        // block is a long piece rather than a wide bar.
        Assert::contains('PROPORTIONAL SCALE', $sheet);
        Assert::contains('BAR LAYOUT • 12 000 mm STOCK', $sheet);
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

    'the whole workbook is drawn in the one house style' => static function (): void {
        $book = entries(CuttingPlanWorkbook::build(plan('12m')));
        $styles = $book['xl/styles.xml'];

        // One typeface pair: body text in Aptos, the big numbers and the sheet
        // titles in Aptos Display. Anything else means a style slipped in from
        // the old sheet.
        Assert::contains('val="Aptos Display"', $styles);
        Assert::true(substr_count($styles, 'val="Aptos"') >= 1, 'the body typeface is missing');
        Assert::false(strpos($styles, 'val="Calibri"') !== false, 'the workbook still names a second typeface');

        // The five surfaces the design is built from, named once in the style
        // table and reused by every sheet.
        foreach ([
            'FF075B4B' => 'the brand band and the section tiles',
            'FF0F806A' => 'the column-header band',
            'FFE6F3ED' => 'the KPI tiles and the totals',
            'FFF3F8F5' => 'the zebra stripe',
        ] as $colour => $what) {
            Assert::contains('<fgColor rgb="' . $colour . '"/>', $styles);
        }
        // The hairline is a border, not a fill: one box round every cell in the
        // used range is what turns a board of cells into a table.
        Assert::contains('<color rgb="FFCADAD2"/>', $styles);

        // A group band names the diameter, its grade, its bar count, its
        // utilisation and whether the count is proven — one line, no table.
        $cutting = $book['xl/worksheets/sheet2.xml'];
        Assert::contains('Ø12  B500BWR  ·  16 bars  ·  96.8 % used  ·  proven optimal', $cutting);
        Assert::contains('Ø16  B500BWR  ·  7 bars  ·  ', $cutting);

        // Every sheet opens the same way: the kicker, then the title at 24 pt.
        foreach ([1, 2, 3, 4] as $index) {
            $sheet = $book['xl/worksheets/sheet' . $index . '.xml'];
            Assert::contains('AXUMATIC REBARCUT', $sheet);
        }
    },

    'the drawn bar uses the plan palette, not arbitrary colours' => static function (): void {
        $book = entries(CuttingPlanWorkbook::build(plan('12m')));
        $styles = $book['xl/styles.xml'];

        Assert::contains('rgb="FF315FE8"', $styles);   // first cut length
        Assert::contains('rgb="FF159B83"', $styles);   // third cut length
        Assert::contains('rgb="FFB9EBDD"', $styles);   // reusable offcut
        Assert::contains('rgb="FFF7C9C9"', $styles);   // scrap
    },

    'the offcut sheet groups remainders and says what is worth keeping' => static function (): void {
        $sheet = entries(CuttingPlanWorkbook::build(plan('12m')))['xl/worksheets/sheet4.xml'];

        Assert::contains('Offcuts and scrap', $sheet);
        Assert::contains('<v>2560</v>', $sheet);   // the one reusable Ø12 offcut
        Assert::contains('<v>1020</v>', $sheet);   // six reusable Ø16 offcuts
        // What to keep and what to throw away, with the totals per diameter.
        Assert::contains('back to the rack', $sheet);
        Assert::contains('too short to reuse', $sheet);
        Assert::contains('reusable · keep', $sheet);
    },

    'the same plan exported twice is byte-identical' => static function (): void {
        // P3-05: an export people email to a client must not change because a
        // minute passed. No clock, no random id, no iteration-order drift.
        $plan = plan('12m');
        $first = CuttingPlanWorkbook::build($plan);
        $second = CuttingPlanWorkbook::build($plan);

        Assert::same(strlen($first), strlen($second));
        Assert::same(hash('sha256', $first), hash('sha256', $second), 'two exports of one plan must match byte for byte');

        // Building something else in between must not leak state into the next build.
        CuttingPlanWorkbook::build(plan('6m'));
        Assert::same(hash('sha256', $first), hash('sha256', CuttingPlanWorkbook::build($plan)));

        $entries = entries($first);
        Assert::true(isset($entries['xl/worksheets/sheet1.xml']), 'the archive is readable');

        // The document stamp is the plan's own moment, not the export's: this is
        // what used to make two exports differ.
        Assert::contains('<dcterms:created xsi:type="dcterms:W3CDTF">2026-12-28T09:15:04Z</dcterms:created>', $entries['docProps/core.xml']);
        Assert::false(
            str_contains($entries['docProps/core.xml'], gmdate('Y-m-d\TH:i')),
            'the package must not be stamped with the current time'
        );

        // The ZIP carries a fixed timestamp rather than "now", so a file diff of
        // two exports is empty. Bytes 10..13 of a local header are DOS time+date.
        $header = unpack('vtime/vdate', substr($first, 10, 4));
        Assert::same(0x0000, $header['time'], 'the ZIP time must not follow the clock');
        Assert::same(0x2821, (int) $header['date'], 'the ZIP date must be the fixed constant');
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
