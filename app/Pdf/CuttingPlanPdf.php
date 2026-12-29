<?php

declare(strict_types=1);

namespace App\Pdf;

use App\Job\PlanText;
use App\Spreadsheet\CuttingPlanWorkbook;
use App\Spreadsheet\Palette;

/**
 * The cutting plan as a PDF: the same report as the workbook, on paper.
 *
 * Layout follows the recorded decision (docs/ADR/0015-*): a **compact report**,
 * not a page per bar — page 1 is the answer (four figures, bars by diameter, the
 * balance, the rules, what is verified), then the bars in one continuous list with
 * each bar drawn to scale, then the offcuts. A 23-bar job is three pages; a
 * 2 000-bar job is many pages of the same two-row block, which is what a
 * print shop and a site office both expect from a schedule.
 *
 * Numbers come from the stored, verified plan; the drawing comes from
 * `pieces_mm` through `CuttingPlanWorkbook::strip()` — the same function the
 * workbook uses, so a bar looks identical on screen, in Excel and on paper.
 */
final class CuttingPlanPdf
{
    private const MARGIN = 40.0;
    private const FOOTER = 34.0;

    /** Height of one bar block: the numbers line plus the drawn strip under it. */
    private const BAR_BLOCK = 25.0;

    private PdfDocument $document;
    private PdfPage $page;
    private float $y = 0.0;

    /** Heading used when a page fills up mid-section. */
    private string $continuation = 'Cutting plan — continued';

    private string $planId = '';

    /** @param array<string,mixed> $plan the `plan` object from SchedulesApi::plan() */
    public static function build(array $plan): string
    {
        $renderer = new self($plan);
        return $renderer->render();
    }

    /** @param array<string,mixed> $plan */
    private function __construct(private readonly array $plan)
    {
        $this->planId = substr((string) ($plan['id'] ?? ''), 0, 6);
        $this->document = (new PdfDocument())
            ->title('Axumatic RebarCut — cutting plan')
            ->createdAt((string) ($plan['created_at'] ?? ''));

        $this->page = $this->document->addPage();
        $this->y = self::MARGIN;
    }

    private function render(): string
    {
        $this->summaryPage();
        $this->barPages();
        $this->offcutPage();
        $this->footers();

        return $this->document->bytes();
    }

    /* ------------------------------------------------------------- the answer -- */

    private function summaryPage(): void
    {
        $plan = $this->plan;
        $totals = self::totals($plan);
        $stock = (int) ($plan['stock_len_mm'] ?? 0);

        $this->page->text(self::MARGIN, $this->y, 'AXUMATIC REBARCUT', [
            'size' => 8, 'bold' => true, 'colour' => PdfPage::rgb(Palette::BRAND_INK),
        ]);
        $this->y += 12;
        $this->page->text(self::MARGIN, $this->y, 'Cutting plan', ['size' => 22, 'bold' => true, 'colour' => PdfPage::rgb(Palette::INK)]);
        $this->y += 27;

        $context = sprintf(
            '%s mm stock · %s · %s%s',
            self::thousands($stock),
            (string) ($plan['filename'] ?? 'schedule'),
            self::when((string) ($plan['created_at'] ?? '')),
            $this->planId === '' ? '' : ' · plan ' . $this->planId
        );
        $this->page->text(self::MARGIN, $this->y, $context, ['size' => 8.5, 'colour' => PdfPage::rgb(Palette::MUTED)]);
        $this->y += 8;
        $this->rule();
        $this->y += 18;

        foreach ($this->wrap((string) ($plan['answer'] ?? ''), $this->contentWidth(), 13.5, true) as $line) {
            $this->page->text(self::MARGIN, $this->y, $line, ['size' => 13.5, 'bold' => true, 'colour' => PdfPage::rgb(Palette::INK)]);
            $this->y += 18;
        }
        $this->y += 8;

        // Four figures, the same four the workbook shows first.
        $cards = [
            ['BARS TO BUY', self::thousands((int) ($totals['bars_needed'] ?? 0))],
            ['STEEL UTILISATION', sprintf('%.1f %%', (float) ($totals['utilisation_pct'] ?? 0))],
            ['REUSABLE OFFCUT', sprintf('%s m', self::metres((int) ($totals['reusable_offcut_mm'] ?? 0)))],
            ['STEEL BOUGHT', sprintf('%s kg', self::kg((float) ($totals['stock_weight_kg'] ?? 0)))],
        ];
        $columnWidth = $this->contentWidth() / 4;
        $top = $this->y;
        foreach ($cards as $index => [$label, $value]) {
            $x = self::MARGIN + $index * $columnWidth;
            $this->page->text($x, $top, $label, ['size' => 7, 'bold' => true, 'colour' => PdfPage::rgb(Palette::MUTED)]);
            $this->page->text($x, $top + 11, $value, ['size' => 17, 'bold' => true, 'colour' => PdfPage::rgb(Palette::INK)]);
        }
        $this->y = $top + 38;

        // The mass line: what is bought and what of it comes off the saw.
        $this->page->text(
            self::MARGIN,
            $this->y,
            sprintf(
                '%s kg bought · %s kg of it cut into pieces',
                self::kg((float) ($totals['stock_weight_kg'] ?? 0)),
                self::kg((float) ($totals['weight_kg'] ?? 0))
            ),
            ['size' => 8.5, 'colour' => PdfPage::rgb(Palette::MUTED)]
        );
        $this->y += 26;

        $this->sectionHeading('BARS BY DIAMETER');
        $this->diameterTable();
        $this->y += 14;

        // A plan built from part of a workbook says so on paper as well as on
        // screen: "optimal" over the pieces that were read is not "optimal" over
        // the drawings in the folder.
        $coverage = PlanText::coverageNote($plan);
        if ($coverage !== '') {
            $this->y -= 4;
            foreach ($this->wrap($coverage, $this->contentWidth() - 12, 8.5, false) as $line) {
                $this->page->text(self::MARGIN, $this->y, $line, ['size' => 8.5, 'colour' => PdfPage::rgb('#B42318')]);
                $this->y += 11;
            }
            $this->y += 6;
        }

        // A missing grade is a fact about the drawing, not a detail of the
        // layout: it has to be visible before anyone orders steel.
        $note = PlanText::gradeNote($plan);
        if ($note !== '') {
            $this->y -= 4;
            foreach ($this->wrap($note, $this->contentWidth() - 12, 8.5, false) as $line) {
                $this->page->text(self::MARGIN, $this->y, $line, ['size' => 8.5, 'colour' => PdfPage::rgb('#B4690E')]);
                $this->y += 11;
            }
            $this->y += 6;
        }

        $this->sectionHeading('COLOUR KEY');
        $this->colourKey();
        $this->y += 14;

        $this->smallPrint($totals);
    }

    private function diameterTable(): void
    {
        $columns = [self::MARGIN, self::MARGIN + 70, self::MARGIN + 200, self::MARGIN + 270, self::MARGIN + 350, self::MARGIN + 470];
        $this->page->text($columns[0], $this->y, 'Diameter', ['size' => 7.5, 'colour' => PdfPage::rgb(Palette::MUTED)]);
        // Six columns of data below, so six labels: the grade had none, and the
        // bar counts sat under a heading that belonged to the grade.
        $this->page->text($columns[1], $this->y, 'Grade', ['size' => 7.5, 'colour' => PdfPage::rgb(Palette::MUTED)]);
        $this->page->textRight($columns[2], $this->y, 'Bars', ['size' => 7.5, 'colour' => PdfPage::rgb(Palette::MUTED)]);
        $this->page->textRight($columns[3], $this->y, 'Pieces', ['size' => 7.5, 'colour' => PdfPage::rgb(Palette::MUTED)]);
        $this->page->textRight($columns[4], $this->y, 'Cut (m)', ['size' => 7.5, 'colour' => PdfPage::rgb(Palette::MUTED)]);
        $this->page->textRight($columns[5], $this->y, 'Used', ['size' => 7.5, 'colour' => PdfPage::rgb(Palette::MUTED)]);
        $this->y += 11;
        $this->rule();
        $this->y += 3;

        foreach (self::groups($this->plan) as $group) {
            $this->page->text($columns[0], $this->y, sprintf('Ø%d', (int) ($group['diameter'] ?? 0)), ['size' => 9.5, 'bold' => true]);
            $this->page->text($columns[1], $this->y, PlanText::grade($group['grade'] ?? ''), ['size' => 9]);
            $this->page->textRight($columns[2], $this->y, self::thousands((int) ($group['bars_needed'] ?? 0)), ['size' => 9.5]);
            $this->page->textRight($columns[3], $this->y, self::thousands((int) ($group['pieces'] ?? 0)), ['size' => 9.5]);
            $this->page->textRight($columns[4], $this->y, self::metres((int) ($group['useful_mm'] ?? 0)), ['size' => 9.5]);
            $this->page->textRight($columns[5], $this->y, sprintf('%.1f %%', (float) ($group['utilisation_pct'] ?? 0)), ['size' => 9.5]);
            $this->y += 13;
            $this->rule(Palette::HEADER);
            $this->y += 2;
        }

        $totals = self::totals($this->plan);
        $this->page->text($columns[0], $this->y, 'Total', ['size' => 9.5, 'bold' => true]);
        $this->page->textRight($columns[2], $this->y, self::thousands((int) ($totals['bars_needed'] ?? 0)), ['size' => 9.5, 'bold' => true]);
        $this->page->textRight($columns[3], $this->y, self::thousands((int) ($totals['pieces'] ?? 0)), ['size' => 9.5, 'bold' => true]);
        $this->page->textRight($columns[4], $this->y, self::metres((int) ($totals['useful_mm'] ?? 0)), ['size' => 9.5, 'bold' => true]);
        $this->page->textRight($columns[5], $this->y, sprintf('%.1f %%', (float) ($totals['utilisation_pct'] ?? 0)), ['size' => 9.5, 'bold' => true]);
        $this->y += 14;
    }

    /** One swatch per cut length, in the order the bars draw them. */
    private function colourKey(): void
    {
        $x = self::MARGIN;
        $rowTop = $this->y;
        foreach (self::lengthColours($this->plan) as $length => $colour) {
            if ($x > self::MARGIN + $this->contentWidth() - 90) {
                $x = self::MARGIN;
                $rowTop += 14;
            }
            $this->page->rect($x, $rowTop, 8, 8, PdfPage::rgb($colour));
            $this->page->text($x + 12, $rowTop - 1, sprintf('%s mm', self::thousands($length)), ['size' => 8.5]);
            $x += 22 + PdfDocument::textWidth(sprintf('%s mm', self::thousands($length)), 8.5);
        }
        $this->y = $rowTop + 18;
    }

    /** @param array<string,mixed> $totals */
    private function smallPrint(array $totals): void
    {
        $params = is_array($this->plan['params'] ?? null) ? $this->plan['params'] : [];
        $proven = self::proven($this->plan);

        $lines = [
            sprintf(
                'Balance  %s m bought = %s m cut + %s m reusable + %s m scrap + %s m kerf + %s m trim',
                self::metres((int) ($totals['total_consumption_mm'] ?? 0)),
                self::metres((int) ($totals['useful_mm'] ?? 0)),
                self::metres((int) ($totals['reusable_offcut_mm'] ?? 0)),
                self::metres((int) ($totals['scrap_mm'] ?? 0)),
                self::metres((int) ($totals['kerf_loss_mm'] ?? 0)),
                self::metres((int) ($totals['trim_loss_mm'] ?? 0))
            ),
            sprintf(
                'Rules  %d mm end trim · %d mm saw kerf · under %s mm is scrap · nominal mass d²/162 kg per metre · plan %s',
                (int) ($params['trim_mm'] ?? 20),
                (int) ($params['kerf_mm'] ?? 5),
                self::thousands((int) ($params['min_reusable_offcut_mm'] ?? 1000)),
                $this->planId === '' ? '—' : $this->planId
            ),
            sprintf(
                'Verified  calculation checked — every bar re-derives from its cut list. Optimisation %s — the bar count is %s. '
                . 'Your check — the cut lengths and the bar shapes come from your drawing and are not checked here.',
                $proven ? 'proven' : 'best found',
                $proven ? 'at its certified minimum' : 'the best found, not proven minimal'
            ),
        ];

        foreach ($lines as $line) {
            foreach ($this->wrap($line, $this->contentWidth(), 8, false) as $wrapped) {
                $this->page->text(self::MARGIN, $this->y, $wrapped, ['size' => 8, 'colour' => PdfPage::rgb(Palette::MUTED)]);
                $this->y += 10.5;
            }
            $this->y += 2;
        }
    }

    /* --------------------------------------------------------------- the bars -- */

    private function barPages(): void
    {
        $stock = (int) ($this->plan['stock_len_mm'] ?? 0);
        $params = is_array($this->plan['params'] ?? null) ? $this->plan['params'] : [];
        $trim = (int) ($params['trim_mm'] ?? 20);
        $kerf = (int) ($params['kerf_mm'] ?? 5);
        $colours = self::stripColours($this->plan);

        $this->continuation = 'Cutting plan — continued';
        // No grey is drawn: at one cell per 250 mm an end trim and a kerf are
        // thinner than a cell, so promising "grey is trim" would be a lie.
        $this->newPage('Cutting plan', sprintf(
            'One row per bar: the cuts in order, then that bar drawn to scale; a white tick is a saw cut. '
            . 'Green is a reusable offcut, red is scrap — the %d mm end trim and %d mm kerf are too thin to draw here.',
            $trim,
            $kerf
        ));

        foreach (self::groups($this->plan) as $group) {
            $this->ensureSpace(70);
            $this->y += 6;
            $this->page->rect(self::MARGIN, $this->y - 4, $this->contentWidth(), 18, PdfPage::rgb(Palette::BRAND_SOFT));
            $this->page->text(
                self::MARGIN + 6,
                $this->y,
                sprintf(
                    'Ø%d   %s   ·   %s bars   ·   %.1f %% used   ·   %s',
                    (int) ($group['diameter'] ?? 0),
                    PlanText::grade($group['grade'] ?? ''),
                    self::thousands((int) ($group['bars_needed'] ?? 0)),
                    (float) ($group['utilisation_pct'] ?? 0),
                    self::humanLabel((string) ($group['optimality'] ?? ''))
                ),
                ['size' => 9.5, 'bold' => true, 'colour' => PdfPage::rgb(Palette::INK)]
            );
            $this->y += 22;

            $this->barHeader();
            foreach (self::bars($group) as $index => $bar) {
                $this->ensureSpace(self::BAR_BLOCK + 8);
                $this->barRow($index + 1, $bar, $stock, $trim, $kerf, $colours, $index % 2 === 1);
            }

            $this->ensureSpace(20);
            $this->rule(Palette::HEADER);
            $this->page->text(self::MARGIN, $this->y + 3, sprintf('Total for Ø%d', (int) ($group['diameter'] ?? 0)), ['size' => 9, 'bold' => true]);
            $this->page->textRight(self::MARGIN + 300, $this->y + 3, self::thousands((int) ($group['pieces'] ?? 0)), ['size' => 9, 'bold' => true]);
            $this->page->textRight(self::MARGIN + 380, $this->y + 3, self::thousands((int) ($group['useful_mm'] ?? 0)), ['size' => 9, 'bold' => true]);
            $this->page->textRight(
                self::MARGIN + 480,
                $this->y + 3,
                sprintf('+ %s', self::thousands((int) ($group['reusable_offcut_mm'] ?? 0) + (int) ($group['scrap_mm'] ?? 0))),
                ['size' => 9, 'colour' => PdfPage::rgb(Palette::MUTED)]
            );
            $this->y += 20;
        }
    }

    private function barHeader(): void
    {
        $muted = PdfPage::rgb(Palette::MUTED);
        $this->page->text(self::MARGIN, $this->y, 'Bar', ['size' => 7, 'colour' => $muted]);
        $this->page->text(self::MARGIN + 26, $this->y, 'Cut list (mm)', ['size' => 7, 'colour' => $muted]);
        $this->page->textRight(self::MARGIN + 300, $this->y, 'Pcs', ['size' => 7, 'colour' => $muted]);
        $this->page->textRight(self::MARGIN + 380, $this->y, 'Cut (mm)', ['size' => 7, 'colour' => $muted]);
        $this->page->textRight(self::MARGIN + 450, $this->y, 'Left (mm)', ['size' => 7, 'colour' => $muted]);
        $this->page->textRight(self::MARGIN + 515, $this->y, 'Offcut', ['size' => 7, 'colour' => $muted]);
        $this->y += 10;
    }

    /**
     * @param array<string,mixed> $bar
     * @param array<int,array{colour:string}> $colours
     */
    private function barRow(int $number, array $bar, int $stock, int $trim, int $kerf, array $colours, bool $tint): void
    {
        $pieces = array_map(static fn (mixed $piece): int => (int) $piece, $bar['pieces_mm'] ?? []);
        $height = self::BAR_BLOCK;
        if ($tint) {
            $this->page->rect(self::MARGIN - 2, $this->y - 2, $this->contentWidth() + 4, $height, [247, 248, 252]);
        }

        $this->page->text(self::MARGIN, $this->y + 1, (string) $number, ['size' => 8.5, 'colour' => PdfPage::rgb(Palette::MUTED)]);
        $this->page->text(self::MARGIN + 26, $this->y + 1, self::cutList($pieces), ['size' => 9]);
        $this->page->textRight(self::MARGIN + 300, $this->y + 1, (string) count($pieces), ['size' => 9]);
        $this->page->textRight(self::MARGIN + 380, $this->y + 1, self::thousands(array_sum($pieces)), ['size' => 9]);
        $this->page->textRight(self::MARGIN + 450, $this->y + 1, self::thousands((int) ($bar['remainder_mm'] ?? 0)), ['size' => 9]);
        $this->page->textRight(
            self::MARGIN + 515,
            $this->y + 1,
            !empty($bar['reusable']) ? 'reusable' : 'scrap',
            ['size' => 8.5, 'colour' => PdfPage::rgb(!empty($bar['reusable']) ? '#0B7D6E' : '#B03A3A')]
        );

        // The drawn bar, full width, straight under its numbers.
        $cells = CuttingPlanWorkbook::strip($bar, $stock, $trim, $kerf, $colours);
        $stripTop = $this->y + 13;
        $cellCount = max(1, count($cells));
        $stripWidth = $this->contentWidth() - 2;
        $cellWidth = $stripWidth / $cellCount;

        // One filled rectangle per *run* of one colour, not per cell: 48 thin
        // fills leave visible seams in most renderers, and a piece is meant to
        // read as one solid stretch of bar anyway. Runs are then separated by a
        // white cut mark, which is the same convention as the workbook.
        $runStart = 0;
        $cuts = [];
        for ($offset = 1; $offset <= $cellCount; $offset++) {
            $currentPiece = $cells[$runStart]['piece'];
            $samePiece = $offset < $cellCount && $cells[$offset]['piece'] === $currentPiece;
            if ($samePiece) {
                continue;
            }
            $this->page->rect(
                self::MARGIN + $runStart * $cellWidth,
                $stripTop,
                ($offset - $runStart) * $cellWidth,
                7,
                PdfPage::rgb($cells[$runStart]['colour'])
            );
            if ($offset < $cellCount) {
                $cuts[] = self::MARGIN + $offset * $cellWidth;
            }
            $runStart = $offset;
        }
        foreach ($cuts as $x) {
            $this->page->rect($x - 0.25, $stripTop, 0.5, 7, [255, 255, 255]);
        }

        $this->y += $height;
        $this->rule(Palette::HEADER);
    }

    /* ------------------------------------------------------------- the offcuts -- */

    private function offcutPage(): void
    {
        $this->continuation = 'Offcuts and scrap — continued';
        $subtitle = 'Grouped by diameter, longest first. The reusable lengths are the cheapest steel on site — take them back to the rack.';
        // Follow the bars on the same sheet when there is room: a 23-bar job then
        // prints on two pages instead of three, and a 2 000-bar job is unaffected.
        if ($this->y < $this->page->height() - self::FOOTER - 120) {
            $this->y += 10;
            $this->page->text(self::MARGIN, $this->y, 'Offcuts and scrap', ['size' => 13, 'bold' => true, 'colour' => PdfPage::rgb(Palette::INK)]);
            $this->y += 15;
            foreach ($this->wrap($subtitle, $this->contentWidth(), 8.5, false) as $line) {
                $this->page->text(self::MARGIN, $this->y, $line, ['size' => 8.5, 'colour' => PdfPage::rgb(Palette::MUTED)]);
                $this->y += 10.5;
            }
            $this->y += 6;
        } else {
            $this->newPage('Offcuts and scrap', $subtitle);
        }
        $totals = self::totals($this->plan);

        foreach (self::groups($this->plan) as $group) {
            $this->ensureSpace(60);
            $remainders = [];
            foreach (self::bars($group) as $bar) {
                $length = (int) ($bar['remainder_mm'] ?? 0);
                if ($length <= 0) {
                    continue;
                }
                $key = (!empty($bar['reusable']) ? 'R' : 'S') . $length;
                $remainders[$key] ??= ['length' => $length, 'count' => 0, 'reusable' => !empty($bar['reusable'])];
                $remainders[$key]['count']++;
            }
            $remainders = array_values($remainders);
            usort($remainders, static function (array $left, array $right): int {
                if ($left['reusable'] !== $right['reusable']) {
                    return $left['reusable'] ? -1 : 1;
                }
                return $right['length'] <=> $left['length'];
            });

            $this->page->text(
                self::MARGIN,
                $this->y,
                sprintf('Ø%d   %s', (int) ($group['diameter'] ?? 0), PlanText::grade($group['grade'] ?? '')),
                ['size' => 10.5, 'bold' => true, 'colour' => PdfPage::rgb(Palette::INK)]
            );
            $this->y += 15;

            $muted = ['size' => 7.5, 'colour' => PdfPage::rgb(Palette::MUTED)];
            $this->page->text(self::MARGIN + 6, $this->y, 'Length', $muted);
            $this->page->textRight(self::MARGIN + 150, $this->y, 'Qty', $muted);
            $this->page->textRight(self::MARGIN + 260, $this->y, 'Total', $muted);
            $this->page->text(self::MARGIN + 280, $this->y, 'Class', $muted);
            $this->y += 11;

            foreach ($remainders as $remainder) {
                $this->ensureSpace(16);
                $this->page->text(self::MARGIN + 6, $this->y, self::thousands($remainder['length']) . ' mm', ['size' => 9]);
                $this->page->textRight(self::MARGIN + 150, $this->y, '× ' . $remainder['count'], ['size' => 9]);
                $this->page->textRight(
                    self::MARGIN + 260,
                    $this->y,
                    self::metres($remainder['length'] * $remainder['count']) . ' m',
                    ['size' => 9]
                );
                $this->page->text(
                    self::MARGIN + 280,
                    $this->y,
                    $remainder['reusable'] ? 'reusable · keep' : 'scrap',
                    ['size' => 8.5, 'colour' => PdfPage::rgb($remainder['reusable'] ? '#0B7D6E' : '#B03A3A')]
                );
                $this->y += 13;
            }
            $this->y += 10;
        }

        $this->ensureSpace(40);
        $this->rule();
        $this->y += 6;
        foreach ($this->wrap(
            sprintf(
                'Keep %s m reusable · scrap %s m. Anything shorter than the minimum reusable length is counted as scrap, not as stock.',
                self::metres((int) ($totals['reusable_offcut_mm'] ?? 0)),
                self::metres((int) ($totals['scrap_mm'] ?? 0))
            ),
            $this->contentWidth(),
            8.5,
            false
        ) as $line) {
            $this->page->text(self::MARGIN, $this->y, $line, ['size' => 8.5, 'colour' => PdfPage::rgb(Palette::MUTED)]);
            $this->y += 11;
        }
    }

    /* --------------------------------------------------------------- plumbing -- */

    private function newPage(string $title, string $subtitle = ''): void
    {
        $this->page = $this->document->addPage();
        $this->y = self::MARGIN;
        $this->page->text(self::MARGIN, $this->y, $title, ['size' => 14, 'bold' => true, 'colour' => PdfPage::rgb(Palette::INK)]);
        $this->y += 18;
        if ($subtitle !== '') {
            foreach ($this->wrap($subtitle, $this->contentWidth(), 8.5, false) as $line) {
                $this->page->text(self::MARGIN, $this->y, $line, ['size' => 8.5, 'colour' => PdfPage::rgb(Palette::MUTED)]);
                $this->y += 10.5;
            }
        }
        $this->y += 4;
        $this->rule();
        $this->y += 10;
    }

    private function sectionHeading(string $text): void
    {
        $this->page->text(self::MARGIN, $this->y, $text, ['size' => 7.5, 'bold' => true, 'colour' => PdfPage::rgb(Palette::BRAND_INK)]);
        $this->y += 9;
        $this->rule();
        $this->y += 6;
    }

    private function rule(string $colour = '#D9DEEA'): void
    {
        $this->page->line(self::MARGIN, $this->y, self::MARGIN + $this->contentWidth(), $this->y, PdfPage::rgb($colour));
    }

    private function contentWidth(): float
    {
        return $this->page->width() - 2 * self::MARGIN;
    }

    private function ensureSpace(float $height): void
    {
        if ($this->y + $height <= $this->page->height() - self::FOOTER - 12) {
            return;
        }
        // A continuation page keeps the section readable without repeating the
        // whole title block: one line, then the rows carry on.
        $this->page = $this->document->addPage();
        $this->y = self::MARGIN;
        $this->page->text(self::MARGIN, $this->y, $this->continuation, ['size' => 9, 'bold' => true, 'colour' => PdfPage::rgb(Palette::MUTED)]);
        $this->y += 12;
        $this->rule();
        $this->y += 8;
        if ($this->continuation === 'Cutting plan — continued') {
            $this->barHeader();
        }
    }

    /** Page numbers, added last because the total is only known at the end. */
    private function footers(): void
    {
        $total = $this->document->pageCount();
        foreach ($this->document->pages() as $index => $page) {
            $y = $page->height() - self::FOOTER;
            $page->line(self::MARGIN, $y - 6, self::MARGIN + $this->contentWidth(), $y - 6, PdfPage::rgb(Palette::HEADER));
            $page->text(
                self::MARGIN,
                $y,
                'Axumatic RebarCut' . ($this->planId === '' ? '' : ' · plan ' . $this->planId),
                ['size' => 7.5, 'colour' => PdfPage::rgb(Palette::MUTED)]
            );
            $page->textRight(self::MARGIN + $this->contentWidth(), $y, sprintf('Page %d of %d', $index + 1, $total), [
                'size' => 7.5, 'colour' => PdfPage::rgb(Palette::MUTED),
            ]);
        }
    }

    /**
     * Greedy word wrap. No hyphenation: a cut list is numbers and a sentence that
     * breaks at a space is read fine.
     *
     * @return list<string>
     */
    private function wrap(string $text, float $width, float $size, bool $bold): array
    {
        $lines = [];
        $current = '';
        foreach (preg_split('/\s+/', trim($text)) ?: [] as $word) {
            if ($word === '') {
                continue;
            }
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            if ($current !== '' && PdfDocument::textWidth($candidate, $size, $bold) > $width) {
                $lines[] = $current;
                $current = $word;
                continue;
            }
            $current = $candidate;
        }
        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines === [] ? [''] : $lines;
    }

    /* ------------------------------------------------------------------ data -- */

    /** @param list<int> $pieces */
    private static function cutList(array $pieces): string
    {
        // The full cut list, not a summary: a bar is cut off this line.
        return implode(' + ', array_map('strval', $pieces));
    }

    /**
     * Cut length → colour, ascending, exactly as the workbook and the screen do it
     * (docs/ADR/0010): a length is one colour everywhere.
     *
     * @param array<string,mixed> $plan
     * @return array<int,string>
     */
    private static function lengthColours(array $plan): array
    {
        $lengths = [];
        foreach (self::groups($plan) as $group) {
            foreach (self::bars($group) as $bar) {
                foreach ($bar['pieces_mm'] ?? [] as $piece) {
                    $lengths[(int) $piece] = true;
                }
            }
        }
        ksort($lengths);

        $out = [];
        $index = 0;
        foreach (array_keys($lengths) as $length) {
            $out[(int) $length] = Palette::piece($index++);
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $plan
     * @return array<int,array{colour:string}>
     */
    private static function stripColours(array $plan): array
    {
        $out = [];
        foreach (self::lengthColours($plan) as $length => $colour) {
            $out[(int) $length] = ['colour' => $colour];
        }

        return $out;
    }

    /** @param array<string,mixed> $plan @return list<array<string,mixed>> */
    private static function groups(array $plan): array
    {
        return is_array($plan['groups'] ?? null) ? array_values($plan['groups']) : [];
    }

    /** @param array<string,mixed> $group @return list<array<string,mixed>> */
    private static function bars(array $group): array
    {
        return is_array($group['bars'] ?? null) ? array_values($group['bars']) : [];
    }

    /** @param array<string,mixed> $plan @return array<string,mixed> */
    private static function totals(array $plan): array
    {
        return is_array($plan['totals'] ?? null) ? $plan['totals'] : [];
    }

    /** @param array<string,mixed> $plan */
    private static function proven(array $plan): bool
    {
        $labels = is_array($plan['optimality'] ?? null) ? array_values($plan['optimality']) : [];
        if ($labels === []) {
            $labels = array_map(static fn (array $group): string => (string) ($group['optimality'] ?? ''), self::groups($plan));
        }

        return $labels !== [] && array_diff($labels, ['PROVEN_OPTIMAL']) === [];
    }

    private static function humanLabel(string $label): string
    {
        return trim(strtolower(str_replace('_', ' ', $label)));
    }

    private static function when(string $iso): string
    {
        $timestamp = strtotime($iso);
        return $timestamp === false ? $iso : gmdate('j M Y, H:i', $timestamp) . ' UTC';
    }

    private static function thousands(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }

    private static function metres(int $millimetres): string
    {
        return number_format($millimetres / 1000, 2, '.', ' ');
    }

    private static function kg(float $kilograms): string
    {
        return number_format($kilograms, 1, '.', ' ');
    }
}
