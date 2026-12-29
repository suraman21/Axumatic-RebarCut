<?php

declare(strict_types=1);

namespace App\Spreadsheet;

use App\Job\PlanText;
use App\Job\PlanSummary;

/**
 * The cutting plan as a workbook somebody opens and understands in five seconds.
 *
 * Design rules, deliberately few:
 *
 *  - **Answer first.** One line says what to buy; four cards repeat the numbers a
 *    site actually asks for (bars, utilisation, offcut, mass) at a glance.
 *  - **Sections, not a wall of cells.** Every block has a small heading with a
 *    hairline under it, and whitespace between blocks. No box grid, no autofilter
 *    arrows, no merged-cell spaghetti.
 *  - **Colour means one thing.** A cut length is a colour on the bar drawing, in
 *    the key, and in the Summary. Nothing else is coloured except the "bars to
 *    buy" card, which is allowed to shout.
 *  - **One row per stock bar**, with the bar drawn to scale beside it in the same
 *    colours — so a full bar looks full and a 160 mm remainder is obvious.
 *
 * Numbers come from the stored, verified plan (`ResultValidator`); the drawing is
 * derived from `pieces_mm`. Nothing here recomputes steel.
 */
final class CuttingPlanWorkbook
{
    /** Resolution of the drawn bar. 48 cells is legible on A4 and on screen. */
    public const STRIP_CELLS = 48;

    /** Summary grid: A is a swatch/margin column, B..I carry data, J is a margin. */
    private const SUMMARY_WIDTHS = [1 => 4, 2 => 26, 3 => 13.5, 4 => 13.5, 5 => 13.5, 6 => 13.5, 7 => 13.5, 8 => 13.5, 9 => 13.5, 10 => 3];

    /** @param array<string,mixed> $plan the `plan` object from SchedulesApi::plan() */
    public static function build(array $plan): string
    {
        $book = new Xlsx('Axumatic RebarCut');
        // The report is stamped with when the plan was solved, not when the file
        // was exported, so the same plan always exports to the same bytes.
        $book->createdAt((string) ($plan['created_at'] ?? ''));
        self::summarySheet($book, $plan);
        self::cuttingSheet($book, $plan);
        self::patternsSheet($book, $plan);
        self::offcutSheet($book, $plan);

        return $book->bytes();
    }

    /* --------------------------------------------------------------- styles -- */

    /** @return array<string,mixed> */
    private static function titleStyle(): array
    {
        return ['bold' => true, 'size' => 18, 'color' => Palette::INK];
    }

    /** @return array<string,mixed> */
    private static function subtitleStyle(): array
    {
        return ['size' => 9.5, 'color' => Palette::MUTED];
    }

    /** @return array<string,mixed> a section heading with a rule under it */
    private static function sectionStyle(): array
    {
        // A filled tile with white caps: the reference's section panels, done with
        // the one primitive an .xlsx always has — a fill.
        return [
            'bold' => true,
            'size' => 9,
            'color' => '#FFFFFF',
            'fill' => Palette::BRAND,
            'align' => 'left',
            'valign' => 'center',
            'indent' => 1,
        ];
    }

    /** @return array<string,mixed> */
    private static function cardLabelStyle(): array
    {
        return ['bold' => true, 'size' => 8, 'color' => Palette::MUTED];
    }

    /** @return array<string,mixed> */
    private static function headerStyle(): array
    {
        // White on the ink band, like the section tiles: one header language
        // across the four sheets, so a table is recognisable before it is read.
        return [
            'bold' => true,
            'size' => 9,
            'color' => '#FFFFFF',
            'fill' => Palette::INK,
            'wrap' => true,
            'valign' => 'bottom',
            'indent' => 1,
        ];
    }

    /** @return array<string,mixed> */
    private static function dataStyle(): array
    {
        return ['border' => 'bottom', 'size' => 10];
    }

    /** @return array<string,mixed> */
    private static function totalStyle(): array
    {
        return ['bold' => true, 'size' => 10, 'fill' => Palette::HEADER, 'border' => 'bottom'];
    }

    /* ------------------------------------------------------------ summary --- */

    /**
     * One screen of answer, one table, one key, three lines of small print.
     *
     * The Summary exists to answer one question — *how many bars do I buy and
     * how are they cut* — so everything that does not serve that question lives
     * on the sheet that needs it: the bar-by-bar list on `Cutting plan`, the
     * remainders on `Offcuts`. Mass, balance and the verification states are
     * three muted lines at the bottom, not three more tables.
     *
     * @param array<string,mixed> $plan
     */
    private static function summarySheet(Xlsx $book, array $plan): void
    {
        $sheet = $book->sheet('Summary', ['rows' => 24, 'cols' => 10]);
        $sheet->widths(self::SUMMARY_WIDTHS)->printSetup('portrait');

        $totals = self::totals($plan);
        $stock = (int) ($plan['stock_len_mm'] ?? 0);

        self::banner(
            $sheet,
            1,
            9,
            'Cutting plan',
            sprintf(
                '%s · %s mm stock · %s',
                (string) ($plan['filename'] ?? ''),
                self::thousands($stock),
                self::when((string) ($plan['created_at'] ?? ''))
            ),
            number_format((float) ($totals['utilisation_pct'] ?? 0), 1) . '% used'
        );

        // The answer, in the largest type on the sheet.
        self::line($sheet, 4, (string) ($plan['answer'] ?? ''), ['bold' => true, 'size' => 13, 'color' => Palette::BRAND_INK], 30);
        $sheet->height(5, 8);

        self::kpiCards($sheet, $plan, $totals, 6);

        // The picture the numbers are: where the steel that was bought ends up,
        // as one stacked bar, with the two masses underneath. A dashboard is a
        // table you can read at a glance, and one bar does what a paragraph of
        // percentages does not.
        $row = self::utilisationStrip($sheet, $plan, $totals, 10);
        $row = self::diameterTable($sheet, $plan, $totals, $row + 1);

        // A plan built from part of a workbook says so in the workbook too.
        $coverageNote = PlanText::coverageNote($plan);
        if ($coverageNote !== '') {
            self::line($sheet, $row, 'Partial  ' . $coverageNote, ['size' => 9, 'color' => '#B42318', 'wrap' => true], 34);
            $row++;
        }

        // A missing grade is an assumption about the drawing, not a layout
        // detail: it gets its own line, and only when there is something to say.
        $gradeNote = PlanText::gradeNote($plan);
        if ($gradeNote !== '') {
            self::line($sheet, $row, 'Note  ' . $gradeNote, ['size' => 9, 'color' => '#B4690E', 'wrap' => true], 30);
            $row++;
        }
        $row = self::colourKey($sheet, $plan, $row + 1);
        // No blank line between the key and the small print: the Summary is one
        // screen by contract, and a spacer is a row that says nothing.
        self::footnotes($sheet, $plan, $totals, $row);
    }

    /** One full-width line: merge, style, height. The sheet is built from these. */
    private static function line(Sheet $sheet, int $row, string $text, array $style, float $height): void
    {
        $sheet->cell($row, 1, $text, $style);
        for ($column = 2; $column <= 9; $column++) {
            $sheet->cell($row, $column, '', $style);
        }
        $sheet->merge($row, 1, $row, 9)->height($row, $height);
    }

    /**
     * A full-width banner: small brand kicker, big title, quiet subtitle, all on
     * the brand ink so the sheet opens with a header rather than with a cell.
     */
    private static function banner(Sheet $sheet, int $row, int $lastColumn, string $title, string $subtitle, string $gauge = ''): void
    {
        $ink = ['fill' => Palette::INK];
        $split = $gauge === '' ? $lastColumn : 6;
        $rows = [
            [$row, 'AXUMATIC REBARCUT', ['bold' => true, 'size' => 8, 'color' => '#8FA3E8'], 15],
            [$row + 1, $title, ['bold' => true, 'size' => 20, 'color' => '#FFFFFF'], 34],
            [$row + 2, $subtitle, ['size' => 9.5, 'color' => '#B9C4DE'], 20],
        ];

        foreach ($rows as [$line, $text, $style, $height]) {
            $sheet->cell($line, 1, $text, $style + $ink);
            for ($column = 2; $column <= $split; $column++) {
                $sheet->cell($line, $column, '', $style + $ink);
            }
            $sheet->merge($line, 1, $line, $split)->height($line, $height);

            if ($gauge === '') {
                continue;
            }

            // The one number the whole document is about, in the corner of the
            // band where a report puts its stamp: readable from arm's length,
            // before a single cell of the table is read.
            for ($column = $split + 1; $column <= $lastColumn; $column++) {
                $sheet->cell($line, $column, '', $style + $ink);
            }
            $sheet->cell($line, $split + 1, $line === $row + 1 ? $gauge : '', [
                'bold' => true,
                'size' => $line === $row + 1 ? 22 : 9,
                'color' => $line === $row + 1 ? '#FFFFFF' : '#8FA3E8',
                'align' => 'right',
                'valign' => 'center',
            ] + $ink);
            $sheet->merge($line, $split + 1, $line, $lastColumn);
        }
    }

    /** A section heading: small brand caps with a hairline rule under the block. */
    private static function section(Sheet $sheet, int $row, string $title): int
    {
        $sheet->cell($row, 1, $title, self::sectionStyle());
        for ($column = 2; $column <= 9; $column++) {
            $sheet->cell($row, $column, '', self::sectionStyle());
        }
        $sheet->height($row, 20);

        return $row + 1;
    }

    /**
     * Four figures on one soft band: bars to buy (the loud one), utilisation,
     * offcut, mass bought. Equal widths, one fill, so it reads as a single strip
     * of numbers rather than as four unrelated boxes.
     *
     * The mass shown is the mass of the **bars bought**, because that is what is
     * ordered and paid for; the mass of the pieces is on the line underneath.
     *
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $totals
     */
    private static function kpiCards(Sheet $sheet, array $plan, array $totals, int $row): void
    {
        $cards = [
            ['Bars to buy', (int) ($totals['bars_needed'] ?? 0), '0', true],
            ['Steel utilisation', ((float) ($totals['utilisation_pct'] ?? 0)) / 100, '0.0%', false],
            ['Reusable offcut', ((int) ($totals['reusable_offcut_mm'] ?? 0)) / 1000, '0.00" m"', false],
            ['Steel bought', self::stockWeightKg($plan, $totals), '#,##0.0" kg"', false],
        ];

        $columns = [[1, 2], [3, 4], [5, 6], [7, 9]];
        $sheet->height($row, 15);
        $sheet->height($row + 1, 30);
        $sheet->height($row + 2, 6);

        foreach ($cards as $index => [$label, $value, $format, $accent]) {
            [$left, $right] = $columns[$index];

            $labelStyle = self::cardLabelStyle() + ['fill' => Palette::BRAND_SOFT];
            $valueStyle = [
                'bold' => true,
                'size' => $accent ? 26 : 20,
                'color' => $accent ? Palette::BRAND_INK : Palette::INK,
                'numFmt' => $format,
                'fill' => Palette::BRAND_SOFT,
            ];

            $sheet->cell($row, $left, $label, $labelStyle);
            $sheet->cell($row + 1, $left, $value, $valueStyle);
            for ($column = $left + 1; $column <= $right; $column++) {
                $sheet->cell($row, $column, '', $labelStyle);
                $sheet->cell($row + 1, $column, '', $valueStyle);
                $sheet->cell($row + 2, $column, '', ['fill' => Palette::BRAND_SOFT]);
            }
            // The last row of the band is a thin tail of the same tint, so the
            // numbers sit inside a band instead of on a hard edge.
            $sheet->cell($row + 2, $left, '', ['fill' => Palette::BRAND_SOFT]);

            $sheet->merge($row, $left, $row, $right);
            $sheet->merge($row + 1, $left, $row + 1, $right);
            $sheet->merge($row + 2, $left, $row + 2, $right);
        }
    }

    /**
     * Where the steel goes: one stacked bar, cut against reusable offcut against
     * scrap against the kerf and trim that turn into sawdust.
     *
     * It is drawn with cell fills rather than an embedded chart on purpose: a
     * chart in an .xlsx is a second document (drawings, relationships, a chart
     * part) that has to survive being opened in Excel, LibreOffice and Google
     * Sheets, and this writer is deliberately a zip of strings with no
     * dependencies (ADR-0016's sibling rule). Nine cells, filled by proportion,
     * say the same thing and cannot break.
     *
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $totals
     */
    private static function utilisationStrip(Sheet $sheet, array $plan, array $totals, int $row): int
    {
        $used = (float) ($totals['useful_mm'] ?? 0);
        $reusable = (float) ($totals['reusable_offcut_mm'] ?? 0);
        $scrap = (float) ($totals['scrap_mm'] ?? 0);
        $lost = (float) ($totals['kerf_loss_mm'] ?? 0) + (float) ($totals['trim_loss_mm'] ?? 0);
        $whole = max(1.0, $used + $reusable + $scrap + $lost);

        $segments = [
            ['label' => 'cut into pieces', 'mm' => $used, 'colour' => Palette::BRAND],
            ['label' => 'reusable offcut', 'mm' => $reusable, 'colour' => Palette::REUSABLE],
            ['label' => 'scrap', 'mm' => $scrap, 'colour' => Palette::SCRAP],
            ['label' => 'kerf and trim', 'mm' => $lost, 'colour' => Palette::TRIM],
        ];

        // Nine cells, shared out by proportion with the largest remainder. A
        // segment that exists always gets at least one cell: 1 % of scrap that
        // cannot be seen on the bar is a number the picture is supposed to be
        // showing, not hiding.
        $cells = 9;
        $shares = [];
        foreach ($segments as $index => $segment) {
            $shares[$index] = ['exact' => $segment['mm'] / $whole * $cells, 'colour' => $segment['colour'], 'mm' => $segment['mm']];
        }

        $allocated = [];
        $left = $cells;
        foreach ($shares as $index => $share) {
            $floor = (int) floor($share['exact']);
            $allocated[$index] = $share['mm'] > 0 ? max(1, $floor) : 0;
            $left -= $allocated[$index];
        }
        // Hand out (or take back) what the minimums left over, largest segment
        // first: the order of the bar never changes, only where it is cut.
        while ($left !== 0) {
            $order = array_keys($shares);
            usort($order, static fn (int $a, int $b): int => $shares[$b]['exact'] <=> $shares[$a]['exact']);
            foreach ($order as $index) {
                if ($left === 0) {
                    break;
                }
                if ($left > 0) {
                    $allocated[$index]++;
                    $left--;
                } elseif ($allocated[$index] > ($shares[$index]['mm'] > 0 ? 1 : 0)) {
                    $allocated[$index]--;
                    $left++;
                }
            }
            if ($left > 0) {
                // More cells than segments with mass: the rest goes to the first.
                $allocated[0] += $left;
                $left = 0;
            }
        }

        $cell = 1;
        foreach ($allocated as $index => $count) {
            for ($i = 0; $i < $count && $cell <= $cells; $i++, $cell++) {
                $sheet->cell($row, $cell, '', ['fill' => $shares[$index]['colour'], 'border' => 'bottom']);
            }
        }
        for (; $cell <= $cells; $cell++) {
            $sheet->cell($row, $cell, '', ['fill' => Palette::TRIM, 'border' => 'bottom']);
        }
        $sheet->height($row, 22);

        $legend = [];
        foreach ($segments as $segment) {
            if ($segment['mm'] <= 0) {
                continue;
            }
            $legend[] = sprintf(
                '%s %s%%',
                $segment['label'],
                number_format($segment['mm'] / $whole * 100, 1)
            );
        }

        self::line(
            $sheet,
            $row + 1,
            sprintf(
                'Where the steel goes  %s  ·  %s kg bought · %s kg of it cut into pieces',
                implode(' · ', $legend),
                self::kg(self::stockWeightKg($plan, $totals)),
                self::kg((float) ($totals['weight_kg'] ?? 0))
            ),
            ['size' => 9, 'color' => Palette::MUTED],
            18
        );

        return $row + 2;
    }

    /**
     * Bars per diameter, and nothing else: the per-diameter scrap, reusable and
     * minimum columns were four more numbers doing no work — the balance line
     * and the Offcuts sheet already say it.
     *
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $totals
     */
    private static function diameterTable(Sheet $sheet, array $plan, array $totals, int $row): int
    {
        $row = self::section($sheet, $row, 'BARS BY DIAMETER');

        $headers = ['Diameter', 'Bars', 'Pieces', 'Cut (m)', 'Used', ''];
        foreach ($headers as $index => $text) {
            $sheet->cell($row, 2 + $index, $text, self::headerStyle() + ['align' => $index === 0 ? 'left' : 'right']);
        }
        $sheet->height($row, 24);
        $row++;

        foreach (self::groups($plan) as $group) {
            $style = self::dataStyle();
            $sheet->cell($row, 2, sprintf('Ø%d  %s', (int) ($group['diameter'] ?? 0), PlanText::grade($group['grade'] ?? '')), $style);
            $sheet->cell($row, 3, (int) ($group['bars_needed'] ?? 0), $style + ['align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell($row, 4, (int) ($group['pieces'] ?? 0), $style + ['align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell($row, 5, ((int) ($group['useful_mm'] ?? 0)) / 1000, $style + ['align' => 'right', 'numFmt' => '#,##0.00']);
            $sheet->cell($row, 6, ((float) ($group['utilisation_pct'] ?? 0)) / 100, $style + ['align' => 'right', 'numFmt' => '0.0%']);
            // The same number as a bar: a column of percentages is read, this is
            // seen. Block characters, not a chart part — see utilisationStrip().
            $sheet->cell($row, 7, self::usageBar((float) ($group['utilisation_pct'] ?? 0)), [
                'size' => 10,
                'color' => Palette::BRAND,
            ] + $style);
            $sheet->merge($row, 7, $row, 9);
            $sheet->height($row, 18);
            $row++;
        }

        $total = self::totalStyle();
        $sheet->cell($row, 2, 'Total', $total);
        $sheet->cell($row, 3, (int) ($totals['bars_needed'] ?? 0), $total + ['align' => 'right', 'numFmt' => '#,##0']);
        $sheet->cell($row, 4, (int) ($totals['pieces'] ?? 0), $total + ['align' => 'right', 'numFmt' => '#,##0']);
        $sheet->cell($row, 5, ((int) ($totals['useful_mm'] ?? 0)) / 1000, $total + ['align' => 'right', 'numFmt' => '#,##0.00']);
        $sheet->cell($row, 6, ((float) ($totals['utilisation_pct'] ?? 0)) / 100, $total + ['align' => 'right', 'numFmt' => '0.0%']);
        $sheet->cell($row, 7, self::usageBar((float) ($totals['utilisation_pct'] ?? 0)), [
            'size' => 10,
            'color' => Palette::BRAND,
        ] + $total);
        $sheet->merge($row, 7, $row, 9);
        $sheet->height($row, 20);

        return $row + 1;
    }

    /**
     * The colour key: a swatch in the margin column, the length beside it, one
     * line per cut length. Grey, green and red are named on the cutting sheet,
     * next to the drawing that uses them.
     *
     * @param array<string,mixed> $plan
     */
    private static function colourKey(Sheet $sheet, array $plan, int $row): int
    {
        $row = self::section($sheet, $row, 'COLOUR KEY');

        foreach (self::lengths($plan) as $length) {
            $sheet->cell($row, 1, '', ['fill' => $length['colour']]);
            $sheet->cell(
                $row,
                2,
                sprintf(
                    '%s mm  ·  %d pieces  ·  %s',
                    self::thousands($length['length']),
                    $length['pieces'],
                    implode(' ', array_map(static fn (int $d): string => 'Ø' . $d, $length['diameters']))
                ),
                ['size' => 10, 'color' => Palette::INK]
            );
            $sheet->height($row, 18);
            $row++;
        }

        return $row;
    }

    /**
     * Three muted lines instead of three tables: the balance, the rules the plan
     * was cut under, and what has and has not been verified (ADR-0011).
     *
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $totals
     */
    private static function footnotes(Sheet $sheet, array $plan, array $totals, int $row): void
    {
        $params = is_array($plan['params'] ?? null) ? $plan['params'] : [];
        $style = ['size' => 9, 'color' => Palette::MUTED, 'wrap' => true, 'valign' => 'top'];

        self::line(
            $sheet,
            $row,
            sprintf(
                'Balance  %s m bought = %s m cut + %s m reusable + %s m scrap + %s m kerf + %s m trim',
                self::metres((int) ($totals['total_consumption_mm'] ?? 0)),
                self::metres((int) ($totals['useful_mm'] ?? 0)),
                self::metres((int) ($totals['reusable_offcut_mm'] ?? 0)),
                self::metres((int) ($totals['scrap_mm'] ?? 0)),
                self::metres((int) ($totals['kerf_loss_mm'] ?? 0)),
                self::metres((int) ($totals['trim_loss_mm'] ?? 0))
            ),
            $style,
            16
        );

        self::line(
            $sheet,
            $row + 1,
            sprintf(
                'Rules  %d mm end trim · %d mm saw kerf · offcuts under %d mm are scrap · nominal mass d²/162 kg per metre · plan %s',
                (int) ($params['trim_mm'] ?? 0),
                (int) ($params['kerf_mm'] ?? 0),
                (int) ($params['min_reusable_offcut_mm'] ?? 0),
                substr((string) ($plan['id'] ?? ''), 0, 12)
            ),
            $style,
            16
        );

        self::line(
            $sheet,
            $row + 2,
            sprintf(
                'Verified  calculation checked — every bar re-derives from its cut list. Optimisation %s — the bar count is %s. '
                . 'Your check — cut lengths, bending allowances and bar shapes come from your schedule, not from this tool.',
                self::proven($plan) ? 'proven' : 'best found',
                self::proven($plan) ? 'at its certified minimum' : 'the best found, not proven minimal'
            ),
            $style,
            30
        );
    }

    /* ----------------------------------------------------------- cutting --- */

    /** @param array<string,mixed> $plan */
    private static function cuttingSheet(Xlsx $book, array $plan): void
    {
        $stock = (int) ($plan['stock_len_mm'] ?? 0);
        $params = is_array($plan['params'] ?? null) ? $plan['params'] : [];
        $trim = (int) ($params['trim_mm'] ?? 20);
        $kerf = (int) ($params['kerf_mm'] ?? 5);
        $lengths = self::lengths($plan);
        $lastCol = 6 + self::STRIP_CELLS;

        $sheet = $book->sheet('Cutting plan', ['rows' => 40, 'cols' => $lastCol]);
        $widths = [1 => 4.5, 2 => 40, 3 => 5.5, 4 => 11, 5 => 12, 6 => 10];
        for ($cell = 0; $cell < self::STRIP_CELLS; $cell++) {
            $widths[7 + $cell] = 1.1;
        }
        $sheet->widths($widths)->printSetup('landscape');

        $totals = self::totals($plan);

        self::banner(
            $sheet,
            1,
            $lastCol,
            'Cutting plan',
            sprintf(
                '%s stock bars · %s pieces · %.1f %% used · %s',
                self::thousands((int) ($totals['bars_needed'] ?? 0)),
                self::thousands((int) ($totals['pieces'] ?? 0)),
                (float) ($totals['utilisation_pct'] ?? 0),
                implode(' · ', array_map(
                    static fn (array $group): string => sprintf(
                        'Ø%d %d bars',
                        (int) ($group['diameter'] ?? 0),
                        (int) ($group['bars_needed'] ?? 0)
                    ),
                    self::groups($plan)
                ))
            )
        );

        // One sentence explains the drawing; nothing else needs saying here.
        $sheet->cell(4, 1, 'One row per bar. The strip is the bar drawn to scale: cut lengths keep their colours, grey is trim and kerf, green a reusable offcut, red scrap.', ['size' => 9, 'color' => Palette::MUTED, 'wrap' => true]);
        $sheet->merge(4, 1, 4, $lastCol)->height(4, 22);
        $sheet->height(5, 8);

        $row = 6;
        foreach (self::groups($plan) as $group) {
            $diameter = (int) ($group['diameter'] ?? 0);
            $bars = self::bars($group);

            $sheet->cell(
                $row,
                1,
                sprintf(
                    'Ø%d  %s  ·  %s bars  ·  %.1f %% used  ·  %s',
                    $diameter,
                    PlanText::grade($group['grade'] ?? ''),
                    self::thousands((int) ($group['bars_needed'] ?? 0)),
                    (float) ($group['utilisation_pct'] ?? 0),
                    self::humanLabel((string) ($group['optimality'] ?? ''))
                ),
                ['bold' => true, 'size' => 11, 'fill' => Palette::BRAND_SOFT, 'color' => Palette::BRAND_INK]
            );
            $sheet->merge($row, 1, $row, $lastCol)->height($row, 24);
            $row++;

            $headers = ['Bar', 'Cut list (mm)', 'Pcs', 'Total (mm)', 'Left (mm)', 'Offcut'];
            foreach ($headers as $index => $text) {
                $sheet->cell($row, $index + 1, $text, self::headerStyle() + ['align' => $index >= 2 ? 'right' : 'left']);
            }
            $sheet->cell($row, 7, sprintf('Bar layout, drawn to scale — 0 → %s mm', self::thousands($stock)), self::headerStyle());
            $sheet->merge($row, 7, $row, $lastCol);
            $sheet->height($row, 24);
            $row++;

            foreach ($bars as $index => $bar) {
                $pieces = array_map(static fn (mixed $piece): int => (int) $piece, $bar['pieces_mm'] ?? []);
                // Alternating tint every other bar: a 52-row list is easier to
                // follow across from the numbers to the drawing.
                $style = self::dataStyle() + ($index % 2 === 1 ? ['fill' => '#F7F8FC'] : []);

                $sheet->cell($row, 1, $index + 1, $style + ['align' => 'right', 'color' => Palette::MUTED]);
                $sheet->cell($row, 2, implode(' + ', $pieces) ?: '—', $style);
                $sheet->cell($row, 3, count($pieces), $style + ['align' => 'right']);
                $sheet->cell($row, 4, array_sum($pieces), $style + ['align' => 'right', 'numFmt' => '#,##0']);
                $sheet->cell($row, 5, (int) ($bar['remainder_mm'] ?? 0), $style + ['align' => 'right', 'numFmt' => '#,##0']);
                $sheet->cell(
                    $row,
                    6,
                    !empty($bar['reusable']) ? 'reusable' : 'scrap',
                    $style + ['color' => !empty($bar['reusable']) ? '#0B7D6E' : '#B03A3A']
                );

                $cells = self::strip($bar, $stock, $trim, $kerf, $lengths);
                $last = array_key_last($cells);
                foreach ($cells as $offset => $cell) {
                    // A white edge ends every stretch of one colour, so the eye
                    // can count the pieces in a bar without reading the cut list.
                    $edge = $offset < $last && $cells[$offset + 1]['piece'] !== $cell['piece'];
                    $sheet->cell($row, 7 + $offset, '', ['fill' => $cell['colour']] + ($edge ? ['border' => 'right'] : []));
                }
                // Close the bar on the right: the strip is the whole stock length.
                $sheet->cell($row, 7 + $last, '', ['fill' => $cells[$last]['colour'], 'border' => 'right']);
                $sheet->height($row, 17);
                $row++;
            }

            $totalStyle = self::totalStyle();
            $sheet->cell($row, 1, '', $totalStyle);
            $sheet->cell($row, 2, sprintf('Total for Ø%d', $diameter), $totalStyle);
            $sheet->cell($row, 3, (int) ($group['pieces'] ?? 0), $totalStyle + ['align' => 'right']);
            $sheet->cell($row, 4, (int) ($group['useful_mm'] ?? 0), $totalStyle + ['align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell($row, 5, (int) ($group['reusable_offcut_mm'] ?? 0) + (int) ($group['scrap_mm'] ?? 0), $totalStyle + ['align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell($row, 6, '', $totalStyle);
            $sheet->merge($row, 7, $row, $lastCol);
            $sheet->cell($row, 7, '', $totalStyle);
            $sheet->height($row, 18);
            $row += 2;
        }

        $sheet->freeze(3, 1);
    }

    /* ----------------------------------------------------------- patterns --- */

    /**
     * Every distinct way a bar is cut, once, with how many bars use it.
     *
     * The cutting sheet answers "what is in bar 7"; this answers "what do I set
     * the saw to, and how many times". On site the pieces for one pattern are cut
     * in one run, so a 23-bar plan made of six patterns means six set-ups, not
     * twenty-three. Nothing here is new steel: the rows are the same `pieces_mm`
     * grouped, so the bar count matches the cutting sheet exactly.
     *
     * Kept on its own tab, never on the Summary: it is a second question, not
     * part of the answer (docs/ADR/0012-*).
     *
     * @param array<string,mixed> $plan
     */
    private static function patternsSheet(Xlsx $book, array $plan): void
    {
        $patterns = self::patterns($plan);
        $bars = array_sum(array_column($patterns, 'count'));

        $sheet = $book->sheet('Patterns', ['rows' => 30, 'cols' => 8]);
        $sheet->widths([1 => 7, 2 => 46, 3 => 9, 4 => 7, 5 => 12, 6 => 12, 7 => 13, 8 => 3])
            ->printSetup('portrait');

        self::banner(
            $sheet,
            1,
            7,
            'Cutting patterns',
            sprintf(
                '%d %s · %s bars',
                count($patterns),
                count($patterns) === 1 ? 'pattern' : 'patterns',
                self::thousands($bars)
            )
        );

        $sheet->cell(4, 1, 'One row per distinct way a bar is cut. Cut every bar of a pattern in one run: fewer saw set-ups than working bar by bar.', ['size' => 9, 'color' => Palette::MUTED, 'wrap' => true]);
        $sheet->merge(4, 1, 4, 7)->height(4, 20);
        $sheet->height(5, 8);

        // "Pcs/bar" and "Bars" side by side must not be misread as totals: one is
        // what comes off a bar, the other is how many bars use this pattern.
        $headers = ['Ø', 'Cut list (mm)', 'Pcs/bar', 'Bars', 'Used (mm)', 'Left (mm)', 'Offcut'];
        $row = 6;
        foreach ($headers as $index => $text) {
            $sheet->cell($row, $index + 1, $text, self::headerStyle() + ['align' => $index >= 2 && $index <= 5 ? 'right' : 'left']);
        }
        $sheet->height($row, 24);
        $row++;

        $cutTotal = 0;
        foreach ($patterns as $pattern) {
            $style = self::dataStyle();
            $sheet->cell($row, 1, sprintf('Ø%d', $pattern['diameter']), $style + ['color' => Palette::MUTED]);
            $sheet->cell($row, 2, self::patternText($pattern['pieces']), $style);
            $sheet->cell($row, 3, count($pattern['pieces']), $style + ['align' => 'right']);
            $sheet->cell($row, 4, $pattern['count'], $style + ['align' => 'right']);
            $sheet->cell($row, 5, $pattern['used'], $style + ['align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell($row, 6, $pattern['remainder'], $style + ['align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell(
                $row,
                7,
                $pattern['reusable'] ? 'reusable' : 'scrap',
                $style + ['color' => $pattern['reusable'] ? '#0B7D6E' : '#B03A3A']
            );
            $sheet->height($row, 17);
            $cutTotal += $pattern['used'] * $pattern['count'];
            $row++;
        }

        $total = self::totalStyle();
        $sheet->cell($row, 1, '', $total);
        $sheet->cell($row, 2, sprintf('Total · %s bars', self::thousands($bars)), $total);
        $sheet->cell($row, 3, '', $total);
        $sheet->cell($row, 4, $bars, $total + ['align' => 'right']);
        $sheet->cell($row, 5, $cutTotal, $total + ['align' => 'right', 'numFmt' => '#,##0']);
        $sheet->cell($row, 6, '', $total);
        $sheet->cell($row, 7, '', $total);
        $sheet->height($row, 19);

        $sheet->freeze(6, 1);
    }

    /**
     * The plan's bars grouped by the exact multiset of pieces on them.
     *
     * Bars of different diameters never share a pattern: the bar is the unit
     * being cut, so Ø12 and Ø16 are different jobs even when the lengths match.
     *
     * @param array<string,mixed> $plan
     * @return list<array{diameter:int,pieces:list<int>,count:int,used:int,remainder:int,reusable:bool}>
     */
    private static function patterns(array $plan): array
    {
        $patterns = [];
        foreach (self::groups($plan) as $group) {
            foreach (self::bars($group) as $bar) {
                $pieces = array_map(static fn (mixed $piece): int => (int) $piece, $bar['pieces_mm'] ?? []);
                // Descending: the longest piece first is how a cut list is read.
                rsort($pieces);
                $key = (int) ($group['diameter'] ?? 0) . '|' . implode('+', $pieces);
                if (!isset($patterns[$key])) {
                    $patterns[$key] = [
                        'diameter' => (int) ($group['diameter'] ?? 0),
                        'pieces' => $pieces,
                        'count' => 0,
                        'used' => array_sum($pieces),
                        'remainder' => (int) ($bar['remainder_mm'] ?? 0),
                        'reusable' => (bool) ($bar['reusable'] ?? false),
                    ];
                }
                $patterns[$key]['count']++;
            }
        }

        $patterns = array_values($patterns);
        // Diameter, then the most-used pattern first: that is the order a saw
        // operator wants the runs in.
        usort($patterns, static function (array $left, array $right): int {
            return [$left['diameter'], -$left['count'], -$left['used']]
                <=> [$right['diameter'], -$right['count'], -$right['used']];
        });

        return $patterns;
    }

    /**
     * `3200 + 2100 × 2` — repeated lengths collapsed, which is how a cutting
     * list is written on a site hoarding.
     *
     * @param list<int> $pieces
     */
    private static function patternText(array $pieces): string
    {
        $counts = [];
        foreach ($pieces as $piece) {
            $counts[$piece] = ($counts[$piece] ?? 0) + 1;
        }

        $parts = [];
        foreach ($counts as $length => $count) {
            $parts[] = $count === 1 ? (string) $length : sprintf('%d × %d', $length, $count);
        }

        return implode(' + ', $parts);
    }

    /* ----------------------------------------------------------- offcuts --- */

    /** @param array<string,mixed> $plan */
    private static function offcutSheet(Xlsx $book, array $plan): void
    {
        $sheet = $book->sheet('Offcuts', ['rows' => 30, 'cols' => 6]);
        $sheet->widths([1 => 20, 2 => 10, 3 => 12, 4 => 26, 5 => 3, 6 => 3])->printSetup('portrait');

        $totals = self::totals($plan);

        self::banner(
            $sheet,
            1,
            4,
            'Offcuts and scrap',
            sprintf(
                '%s m reusable · %s m scrap',
                self::metres((int) ($totals['reusable_offcut_mm'] ?? 0)),
                self::metres((int) ($totals['scrap_mm'] ?? 0))
            )
        );

        $sheet->cell(4, 1, 'Grouped by diameter, longest first. Take the reusable lengths back to the rack: they are the cheapest steel on site.', ['size' => 9, 'color' => Palette::MUTED, 'wrap' => true]);
        $sheet->merge(4, 1, 4, 4)->height(4, 20);
        $sheet->height(5, 8);

        $row = 6;
        foreach (self::groups($plan) as $group) {
            $remainders = [];
            foreach (self::bars($group) as $bar) {
                $length = (int) ($bar['remainder_mm'] ?? 0);
                if ($length <= 0) {
                    continue;
                }
                $key = ($bar['reusable'] ?? false ? 'R' : 'S') . $length;
                $remainders[$key] ??= ['length' => $length, 'count' => 0, 'reusable' => (bool) ($bar['reusable'] ?? false)];
                $remainders[$key]['count']++;
            }

            // Reusable offcuts first, each class by length descending: the pieces
            // worth walking back to the rack are at the top of the list.
            $remainders = array_values($remainders);
            usort($remainders, static function (array $left, array $right): int {
                if ($left['reusable'] !== $right['reusable']) {
                    return $left['reusable'] ? -1 : 1;
                }
                return $right['length'] <=> $left['length'];
            });

            $sheet->cell($row, 1, sprintf('Ø%d  %s', (int) ($group['diameter'] ?? 0), (string) ($group['grade'] ?? '')), [
                'bold' => true,
                'size' => 11,
                'fill' => Palette::BRAND_SOFT,
                'color' => Palette::BRAND_INK,
            ]);
            $sheet->merge($row, 1, $row, 4)->height($row, 22);
            $row++;

            foreach (['Offcut (mm)', 'Bars', 'Total (m)', 'Class'] as $index => $text) {
                $sheet->cell($row, $index + 1, $text, self::headerStyle() + ['align' => $index >= 1 && $index <= 2 ? 'right' : 'left']);
            }
            $sheet->height($row, 22);
            $row++;

            $reusableTotal = 0;
            $reusableBars = 0;
            $scrapTotal = 0;
            $scrapBars = 0;
            foreach ($remainders as $remainder) {
                $style = self::dataStyle();
                $sheet->cell($row, 1, $remainder['length'], $style + ['numFmt' => '#,##0']);
                $sheet->cell($row, 2, $remainder['count'], $style + ['align' => 'right']);
                $sheet->cell($row, 3, $remainder['length'] * $remainder['count'] / 1000, $style + ['align' => 'right', 'numFmt' => '#,##0.00']);
                $sheet->cell(
                    $row,
                    4,
                    $remainder['reusable'] ? 'reusable · keep' : 'scrap',
                    $style + ['color' => $remainder['reusable'] ? '#0B7D6E' : '#B03A3A']
                );
                if ($remainder['reusable']) {
                    $reusableTotal += $remainder['length'] * $remainder['count'];
                    $reusableBars += $remainder['count'];
                } else {
                    $scrapTotal += $remainder['length'] * $remainder['count'];
                    $scrapBars += $remainder['count'];
                }
                $sheet->height($row, 17);
                $row++;
            }

            $total = self::totalStyle();
            $summary = [
                ['Keep', $reusableBars, $reusableTotal, 'back to the rack', '#0B7D6E'],
                ['Scrap', $scrapBars, $scrapTotal, 'too short to reuse', '#B03A3A'],
            ];
            foreach ($summary as [$label, $bars, $millimetres, $note, $colour]) {
                $sheet->cell($row, 1, $label, $total + ['color' => $colour]);
                $sheet->cell($row, 2, (int) $bars, $total + ['align' => 'right']);
                $sheet->cell($row, 3, $millimetres / 1000, $total + ['align' => 'right', 'numFmt' => '#,##0.00']);
                $sheet->cell($row, 4, $note, $total + ['size' => 9, 'color' => Palette::MUTED]);
                $sheet->height($row, 19);
                $row++;
            }

            $row++;
        }
    }

    /* ----------------------------------------------------------- shared --- */

    /**
     * Every distinct cut length in the plan, ascending, with its colour and how
     * many pieces of it are needed.
     *
     * @param array<string,mixed> $plan
     * @return array<int,array{length:int,colour:string,pieces:int,diameters:list<int>}>
     */
    private static function lengths(array $plan): array
    {
        $lengths = [];
        foreach (self::groups($plan) as $group) {
            foreach (self::bars($group) as $bar) {
                foreach ($bar['pieces_mm'] ?? [] as $piece) {
                    $length = (int) $piece;
                    $lengths[$length] ??= ['pieces' => 0, 'diameters' => []];
                    $lengths[$length]['pieces']++;
                    $diameter = (int) ($group['diameter'] ?? 0);
                    if (!in_array($diameter, $lengths[$length]['diameters'], true)) {
                        $lengths[$length]['diameters'][] = $diameter;
                    }
                }
            }
        }

        ksort($lengths);
        $out = [];
        $index = 0;
        foreach ($lengths as $length => $info) {
            $out[$length] = [
                'length' => (int) $length,
                'colour' => Palette::piece($index++),
                'pieces' => $info['pieces'],
                'diameters' => $info['diameters'],
            ];
        }

        return $out;
    }

    /**
     * One stock bar sliced into `STRIP_CELLS` cells: what sits at each position.
     *
     * @param array<string,mixed> $bar
     * Each cell also carries the segment it belongs to (`piece`): 0 or more for a
     * cut, -1 for end trim, -2 for the remainder, -3 for saw kerf. The cutting
     * sheet uses it to draw a cut mark exactly where one piece ends and the next
     * begins — otherwise a bar of four equal pieces reads as one solid block.
     *
     * @param array<int,array{colour:string}> $lengths
     * @return list<array{colour:string,label:string,piece:int}>
     */
    public static function strip(array $bar, int $stock, int $trim, int $kerf, array $lengths): array
    {
        $cells = [];
        $slice = $stock / self::STRIP_CELLS;

        $pieces = [];
        $position = $trim;
        foreach ($bar['pieces_mm'] ?? [] as $piece) {
            $length = (int) $piece;
            $pieces[] = ['start' => $position, 'end' => $position + $length, 'length' => $length, 'index' => count($pieces)];
            $position += $length + $kerf;
        }
        $remainderStart = min($position, $stock);
        $reusable = (bool) ($bar['reusable'] ?? false);

        for ($cell = 0; $cell < self::STRIP_CELLS; $cell++) {
            $from = $cell * $slice;
            $to = $from + $slice;
            $middle = ($from + $to) / 2;

            if ($middle < $trim) {
                $cells[] = ['colour' => Palette::TRIM, 'label' => 'end trim ' . $trim . ' mm', 'piece' => -1];
                continue;
            }

            $picked = null;
            foreach ($pieces as $piece) {
                if ($middle >= $piece['start'] && $middle < $piece['end']) {
                    $picked = $piece;
                    break;
                }
            }
            if ($picked !== null) {
                $colour = $lengths[$picked['length']]['colour'] ?? Palette::piece(0);
                $cells[] = ['colour' => $colour, 'label' => $picked['length'] . ' mm', 'piece' => $picked['index']];
                continue;
            }

            if ($middle >= $remainderStart) {
                $cells[] = [
                    'colour' => $reusable ? Palette::REUSABLE : Palette::SCRAP,
                    'label' => ($reusable ? 'reusable offcut ' : 'scrap ') . (int) ($bar['remainder_mm'] ?? 0) . ' mm',
                    'piece' => -2,
                ];
                continue;
            }

            $cells[] = ['colour' => Palette::TRIM, 'label' => 'saw kerf ' . $kerf . ' mm', 'piece' => -3];
        }

        return $cells;
    }

    /**
     * @param array<string,mixed> $plan
     * @return list<array<string,mixed>>
     */
    private static function groups(array $plan): array
    {
        return is_array($plan['groups'] ?? null) ? array_values($plan['groups']) : [];
    }

    /**
     * @param array<string,mixed> $group
     * @return list<array<string,mixed>>
     */
    private static function bars(array $group): array
    {
        return is_array($group['bars'] ?? null) ? array_values($group['bars']) : [];
    }

    /** @param array<string,mixed> $plan @return list<array<string,mixed>> */
    private static function barsOf(array $plan): array
    {
        $all = [];
        foreach (self::groups($plan) as $group) {
            foreach (self::bars($group) as $bar) {
                $all[] = $bar;
            }
        }
        return $all;
    }

    /** @param array<string,mixed> $plan @return array<string,mixed> */
    private static function totals(array $plan): array
    {
        return is_array($plan['totals'] ?? null) ? $plan['totals'] : [];
    }

    /** @param array<string,mixed> $plan */
    private static function optimalityText(array $plan): string
    {
        $labels = is_array($plan['optimality'] ?? null) ? $plan['optimality'] : [];
        if ($labels === []) {
            return 'optimality not stated';
        }
        $proven = !array_diff($labels, ['PROVEN_OPTIMAL']);

        return implode(' / ', array_map(static fn (mixed $label): string => self::humanLabel((string) $label), $labels))
            . ($proven ? ' · every diameter at its proven minimum number of bars' : '');
    }

    /** `PROVEN_OPTIMAL` reads badly in a report; `proven optimal` does not. */
    private static function humanLabel(string $label): string
    {
        return trim(strtolower(str_replace('_', ' ', $label)));
    }

    private static function when(string $iso): string
    {
        $timestamp = strtotime($iso);
        return $timestamp === false ? $iso : gmdate('j M Y, H:i', $timestamp) . ' UTC';
    }

    /**
     * Mass of the bars actually bought. Falls back to d²/162 per group when the
     * stored plan predates the field, so an old plan still reports the truth.
     *
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $totals
     */
    private static function stockWeightKg(array $plan, array $totals): float
    {
        if (isset($totals['stock_weight_kg']) && (float) $totals['stock_weight_kg'] > 0) {
            return (float) $totals['stock_weight_kg'];
        }

        $stock = (int) ($plan['stock_len_mm'] ?? 0);
        $total = 0.0;
        foreach (self::groups($plan) as $group) {
            $total += PlanSummary::weightKg((int) ($group['diameter'] ?? 0), (int) ($group['bars_needed'] ?? 0) * $stock);
        }

        return round($total, 1);
    }

    /** @param array<string,mixed> $plan */
    private static function proven(array $plan): bool
    {
        $labels = is_array($plan['optimality'] ?? null) ? array_values($plan['optimality']) : [];
        if ($labels === []) {
            $labels = array_map(static fn (array $group): string => (string) ($group['optimality'] ?? ''), self::groups($plan));
        }

        return $labels !== [] && !array_diff($labels, ['PROVEN_OPTIMAL']);
    }

    /**
     * `█████████░ 94.6 %` — twenty cells of block characters, the filled part in
     * proportion. Deterministic, printable, and readable in a monospaced cell.
     */
    private static function usageBar(float $percent): string
    {
        $width = 20;
        $filled = (int) round(max(0.0, min(100.0, $percent)) / 100 * $width);

        return str_repeat('█', $filled) . str_repeat('░', $width - $filled)
            . '  ' . number_format($percent, 1) . '%';
    }

    private static function kg(float $value): string
    {
        return number_format($value, 1, '.', '');
    }

    private static function thousands(int $value): string
    {
        return (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ' ', (string) $value);
    }

    private static function metres(int $millimetres): string
    {
        return number_format($millimetres / 1000, 2, '.', '');
    }
}
