<?php

declare(strict_types=1);

use App\Pdf\CuttingPlanPdf;
use Tests\Assert;

require_once __DIR__ . '/Support/Fakes.php';

use function Tests\Support\plan;

/**
 * The PDF as a report: does it say the same thing as the workbook, is every bar
 * drawn, and does a large schedule still lay out?
 *
 * The bytes are checked here; that a *real* PDF reader accepts them is
 * `tools/pdf_check.py` (pypdf) — the same division of labour as the workbook.
 */
return [
    'the PDF leads with the answer and the four figures' => static function (): void {
        $pdf = CuttingPlanPdf::build(plan('12m'));

        Assert::true(str_starts_with($pdf, "%PDF-1.4"), 'a PDF');

        // Page one is the answer, before any bar is drawn.
        $summary = pdf_page($pdf, 1);
        Assert::contains('AXUMATIC REBARCUT', $summary);
        Assert::contains('Cutting plan', $summary);
        Assert::contains('BARS TO BUY', $summary);
        Assert::contains('STEEL UTILISATION', $summary);
        Assert::contains('STEEL BOUGHT', $summary);
        Assert::contains('BARS BY DIAMETER', $summary);
        Assert::contains('COLOUR KEY', $summary);
        Assert::contains('23 bars of 12 000 mm', $summary);
        Assert::contains('Balance', $summary);
        Assert::contains('Verified', $summary);

        // WinAnsi bytes, not UTF-8: the core fonts have no unicode.
        Assert::contains("\xD8" . '12', $summary);
        Assert::false(strpos($summary, "\xC3\x98") !== false, 'no UTF-8 Ø may leak into the stream');
    },

    'every stock bar is drawn, and the offcuts follow' => static function (): void {
        $pdf = CuttingPlanPdf::build(plan('12m'));
        $pages = pdf_pages($pdf);

        Assert::same(3, count($pages), 'the answer, the bars, the offcuts');
        Assert::contains('One row per bar', $pages[1]);
        Assert::contains('Offcuts and scrap', $pages[2]);
        Assert::contains('reusable', $pages[2]);

        // One bar number and one drawn strip per bar of the plan: 23 bars, each
        // with at least one filled run.
        $bars = substr_count($pages[1], 're f');
        Assert::true($bars >= 23, 'expected a drawn strip for every bar, found ' . $bars . ' filled runs');

        // The cut lists are on the page verbatim, not summarised away.
        Assert::contains('2350 + 2350 + 2350 + 2350', $pages[1]);
        Assert::contains('3035 + 3035 + 2435 + 2435', $pages[1]);
    },

    'every table names its columns, including the grade' => static function (): void {
        // Six values in a row and five headings is how the bar counts ended up
        // under a heading meant for the grade.
        $pdf = CuttingPlanPdf::build(plan('12m'));
        $summary = pdf_text($pdf, 1);

        foreach (['Diameter', 'Grade', 'Bars', 'Pieces', 'Cut (m)', 'Used'] as $heading) {
            Assert::contains($heading, $summary);
        }
        Assert::contains('B500BWR', $summary);

        // And the offcut register: "2.56" on its own was a mystery number.
        $offcuts = pdf_text($pdf, 3);
        foreach (['Length', 'Qty', 'Total', 'Class'] as $heading) {
            Assert::contains($heading, $offcuts);
        }
        Assert::contains('2.56 m', $offcuts);
    },

    'a schedule with no grade says so on the page, not in an empty cell' => static function (): void {
        // The customer's own file has no grade column. The plan is still valid —
        // grouped by diameter — but it has to say that out loud.
        $plan = plan('12m');
        foreach ($plan['groups'] as $index => $group) {
            $plan['groups'][$index]['grade'] = '';
        }

        $pdf = CuttingPlanPdf::build($plan);

        Assert::contains('grade not given', pdf_text($pdf, 1));
        Assert::contains('No grade is given for Ø12 and Ø16', pdf_text($pdf, 1));
        Assert::contains('must not be mixed', pdf_text($pdf, 1));

        // Named on every page that shows the group, not just the summary.
        Assert::contains('grade not given', pdf_text($pdf, 2));
        Assert::contains('grade not given', pdf_text($pdf, 3));

        // A graded plan must not carry the warning at all.
        Assert::false(strpos(pdf_page(CuttingPlanPdf::build(plan('12m')), 1), 'No grade is given') !== false);
    },

    'a 6 m plan renders with its own answer' => static function (): void {
        $pdf = CuttingPlanPdf::build(plan('6m'));

        Assert::contains('52 bars of 6 000 mm', pdf_page($pdf, 1));
        Assert::true(count(pdf_pages($pdf)) >= 3, 'the bars need their own pages');
    },

    'the page footer numbers the pages and names the plan' => static function (): void {
        $pages = pdf_pages(CuttingPlanPdf::build(plan('12m')));

        Assert::contains('Page 1 of 3', $pages[0]);
        Assert::contains('Page 3 of 3', $pages[2]);
        // Six characters of the plan id, as small print — support, not reading.
        Assert::contains('plan 9c1e7d', $pages[0]);
    },

    'the same plan exported twice is byte-identical' => static function (): void {
        $plan = plan('12m');

        Assert::same(hash('sha256', CuttingPlanPdf::build($plan)), hash('sha256', CuttingPlanPdf::build($plan)));

        // Building another plan in between must not leak state into the next one.
        CuttingPlanPdf::build(plan('6m'));
        Assert::same(
            hash('sha256', CuttingPlanPdf::build($plan)),
            hash('sha256', CuttingPlanPdf::build($plan))
        );
    },

    'a two-thousand-bar schedule still lays out: pages break, size and time stay bounded' => static function (): void {
        // The acceptance criterion for P3-04 is that a large job renders under
        // the memory budget. The sandbox has no 2 000-bar plan, so grow the
        // recorded one — the layout cost is what is being measured, not solver
        // arithmetic.
        $plan = plan('12m');
        $groups = [];
        foreach ($plan['groups'] as $group) {
            $bars = [];
            for ($copy = 0; $copy < 44; $copy++) {
                foreach ($group['bars'] as $bar) {
                    $bars[] = $bar;
                }
            }
            $group['bars'] = $bars;
            $group['bars_needed'] = count($bars);
            $groups[] = $group;
        }
        $plan['groups'] = $groups;

        $startedAt = microtime(true);
        $pdf = CuttingPlanPdf::build($plan);
        $elapsedMs = (microtime(true) - $startedAt) * 1000;
        $peakMb = memory_get_peak_usage(true) / 1048576;

        $pages = pdf_pages($pdf);
        Assert::true(count($pages) > 20, 'a long schedule must break over many pages, got ' . count($pages));
        Assert::true(strlen($pdf) < 6 * 1024 * 1024, 'the file must stay small enough to email: ' . strlen($pdf));
        Assert::true($elapsedMs < 10000, 'rendering took ' . round($elapsedMs) . ' ms');
        Assert::contains('Page 1 of ' . count($pages), $pages[0]);
        // The continuation heading is WinAnsi in the stream, so look for the word,
        // not for the UTF-8 em dash.
        Assert::contains('continued', $pdf);
    },
];

/** The content stream of page `$number`, as written (WinAnsi bytes). */
function pdf_page(string $pdf, int $number): string
{
    $pages = pdf_pages($pdf);
    Assert::true(isset($pages[$number - 1]), 'page ' . $number . ' is missing');

    return $pages[$number - 1];
}

/**
 * The text of page `$number`, with PDF literal escapes undone and the few
 * WinAnsi characters the report uses turned back into UTF-8 — so a test can ask
 * for `Cut (m)` or `Ø12` the way the reader sees them.
 */
function pdf_text(string $pdf, int $number): string
{
    $stream = pdf_page($pdf, $number);

    return str_replace(
        ['\\(', '\\)', '\\\\', "\xD8", "\xB7", "\x97", "\xD7", "\x96"],
        ['(', ')', '\\', 'Ø', '·', '—', '×', '–'],
        $stream
    );
}

/** @return list<string> each page's content stream, in order */
function pdf_pages(string $pdf): array
{
    // Content streams are uncompressed on purpose (see PdfDocument), so they can
    // be read out of the file exactly as the reader will see them.
    preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $matches);

    return $matches[1];
}
