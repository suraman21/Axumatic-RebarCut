<?php

declare(strict_types=1);

namespace App\Spreadsheet;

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
        self::summarySheet($book, $plan);
        self::cuttingSheet($book, $plan);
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
        return ['bold' => true, 'size' => 9, 'color' => Palette::BRAND_INK, 'border' => 'bottom'];
    }

    /** @return array<string,mixed> */
    private static function cardLabelStyle(): array
    {
        return ['bold' => true, 'size' => 8, 'color' => Palette::MUTED];
    }

    /** @return array<string,mixed> */
    private static function headerStyle(): array
    {
        return ['bold' => true, 'size' => 9, 'color' => Palette::MUTED, 'fill' => Palette::HEADER, 'border' => 'bottom', 'wrap' => true, 'valign' => 'bottom'];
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

    /** @param array<string,mixed> $plan */
    private static function summarySheet(Xlsx $book, array $plan): void
    {
        $sheet = $book->sheet('Summary', ['rows' => 40, 'cols' => 10]);
        $sheet->widths(self::SUMMARY_WIDTHS)->printSetup('portrait');

        $totals = self::totals($plan);
        $stock = (int) ($plan['stock_len_mm'] ?? 0);
        $bought = max(1, (int) ($totals['total_consumption_mm'] ?? 0));

        self::banner(
            $sheet,
            1,
            9,
            'Cutting plan',
            sprintf(
                '%s · %d mm stock · planned %s',
                (string) ($plan['filename'] ?? ''),
                $stock,
                self::when((string) ($plan['created_at'] ?? ''))
            )
        );

        // The answer, given the whole width and the largest type on the sheet.
        $sheet->cell(4, 1, (string) ($plan['answer'] ?? ''), ['bold' => true, 'size' => 13, 'color' => Palette::BRAND_INK]);
        for ($column = 2; $column <= 9; $column++) {
            $sheet->cell(4, $column, '', ['bold' => true, 'size' => 13, 'color' => Palette::BRAND_INK]);
        }
        $sheet->merge(4, 1, 4, 9)->height(4, 30);
        $sheet->height(5, 10);

        self::kpiCards($sheet, $plan, $totals, 6);

        $row = 11;
        $row = self::factBlock($sheet, $plan, $totals, $row);
        $row = self::diameterTable($sheet, $plan, $totals, $row + 1);
        $row = self::wasteTable($sheet, $plan, $totals, $bought, $row + 1);
        $row = self::massTable($sheet, $plan, $totals, $row + 1);
        $row = self::legendTable($sheet, $plan, $row + 1);

        $row = self::section($sheet, $row + 1, 'WHAT IS VERIFIED — AND WHAT IS NOT');

        // Three levels, kept apart on purpose. A plan can be arithmetically
        // perfect and still be built from the wrong drawing, so the report says
        // which of the three has been checked instead of claiming one "verified".
        $ledger = [
            [
                'Calculation',
                'CHECKED',
                Palette::GOOD,
                'every bar re-derives from its cut list, and pieces + kerf + trim + offcut add up to the bars bought, to the millimetre',
            ],
            [
                'Optimisation',
                self::proven($plan) ? 'PROVEN' : 'BEST FOUND',
                self::proven($plan) ? Palette::GOOD : Palette::ATTENTION,
                self::proven($plan)
                    ? 'each diameter is at its certified minimum bar count, so no shorter cutting list exists for these pieces'
                    : 'the search stopped at the best list it found; the certified minimum was not reached for every diameter',
            ],
            [
                'Engineering input',
                'YOUR CHECK',
                Palette::ATTENTION,
                'the cut lengths are taken from your schedule exactly as given — bending allowances, bar shapes and the kerf/trim you entered are not verified by this tool',
            ],
        ];

        foreach ($ledger as [$level, $status, $colour, $detail]) {
            $sheet->cell($row, 2, $level, ['bold' => true, 'size' => 10, 'color' => Palette::INK, 'valign' => 'top']);
            $sheet->cell($row, 3, $status, ['bold' => true, 'size' => 8, 'color' => $colour, 'valign' => 'top']);
            $sheet->cell($row, 4, $detail, ['size' => 9, 'color' => Palette::MUTED, 'wrap' => true, 'valign' => 'top']);
            for ($column = 5; $column <= 9; $column++) {
                $sheet->cell($row, $column, '', ['size' => 9, 'color' => Palette::MUTED, 'valign' => 'top']);
            }
            $sheet->merge($row, 4, $row, 9)->height($row, 26);
            $row++;
        }
    }

    /**
     * The mass reconciliation an engineer asks for: what was cut, what was
     * bought, and the difference that sits in the offcut rack.
     *
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $totals
     */
    private static function massTable(Sheet $sheet, array $plan, array $totals, int $row): int
    {
        $sheet->cell($row, 1, 'MATERIAL MASS — nominal d²/162 kg per metre, the figure steel is sold on', self::sectionStyle());
        for ($column = 2; $column <= 9; $column++) {
            $sheet->cell($row, $column, '', self::sectionStyle());
        }
        $sheet->height($row, 22);
        $row++;

        $headers = [2 => 'Diameter', 3 => 'kg/m', 4 => 'Pieces (kg)', 5 => 'Bought (kg)', 6 => 'Left over (kg)'];
        foreach ($headers as $column => $text) {
            $sheet->cell($row, $column, $text, self::headerStyle() + ['align' => $column === 2 ? 'left' : 'right']);
        }
        $sheet->height($row, 24);
        $row++;

        $pieces = 0.0;
        $bought = 0.0;
        foreach (self::groups($plan) as $group) {
            $diameter = (int) ($group['diameter'] ?? 0);
            $groupPieces = (float) ($group['weight_kg'] ?? PlanSummary::weightKg($diameter, (int) ($group['useful_mm'] ?? 0)));
            $groupBought = (float) ($group['stock_weight_kg'] ?? PlanSummary::weightKg($diameter, (int) ($group['bars_needed'] ?? 0) * (int) ($plan['stock_len_mm'] ?? 0)));
            $pieces += $groupPieces;
            $bought += $groupBought;

            $style = self::dataStyle();
            $sheet->cell($row, 2, sprintf('Ø%d  %s', $diameter, (string) ($group['grade'] ?? '')), $style);
            $sheet->cell($row, 3, PlanSummary::weightKg($diameter, 1000), $style + ['align' => 'right', 'numFmt' => '0.000']);
            $sheet->cell($row, 4, $groupPieces, $style + ['align' => 'right', 'numFmt' => '#,##0.0']);
            $sheet->cell($row, 5, $groupBought, $style + ['align' => 'right', 'numFmt' => '#,##0.0']);
            $sheet->cell($row, 6, $groupBought - $groupPieces, $style + ['align' => 'right', 'numFmt' => '#,##0.0']);
            $sheet->height($row, 17);
            $row++;
        }

        $total = self::totalStyle();
        $sheet->cell($row, 2, 'Total', $total);
        $sheet->cell($row, 3, '', $total);
        $sheet->cell($row, 4, $pieces, $total + ['align' => 'right', 'numFmt' => '#,##0.0']);
        $sheet->cell($row, 5, $bought, $total + ['align' => 'right', 'numFmt' => '#,##0.0']);
        $sheet->cell($row, 6, $bought - $pieces, $total + ['align' => 'right', 'numFmt' => '#,##0.0']);
        $sheet->height($row, 18);
        $row++;

        // One line says what the difference is, before anybody mistakes it for
        // waste or for a rounding error.
        $sheet->cell(
            $row,
            2,
            sprintf(
                '%s kg is bought and %s kg is cut: the %s kg between them is the offcut and scrap already listed above.',
                self::kg($bought),
                self::kg($pieces),
                self::kg($bought - $pieces)
            ),
            ['size' => 9, 'color' => Palette::MUTED, 'wrap' => true]
        );
        for ($column = 3; $column <= 9; $column++) {
            $sheet->cell($row, $column, '', ['size' => 9, 'color' => Palette::MUTED]);
        }
        $sheet->merge($row, 2, $row, 9)->height($row, 24);

        return $row + 1;
    }

    /**
     * A full-width banner: small brand kicker, big title, quiet subtitle, all on
     * the brand ink so the sheet opens with a header rather than with a cell.
     */
    private static function banner(Sheet $sheet, int $row, int $lastColumn, string $title, string $subtitle): void
    {
        $ink = ['fill' => Palette::INK];
        $rows = [
            [$row, 'AXUMATIC REBARCUT', ['bold' => true, 'size' => 8, 'color' => '#8FA3E8'], 15],
            [$row + 1, $title, ['bold' => true, 'size' => 20, 'color' => '#FFFFFF'], 34],
            [$row + 2, $subtitle, ['size' => 9.5, 'color' => '#B9C4DE'], 20],
        ];

        foreach ($rows as [$line, $text, $style, $height]) {
            $sheet->cell($line, 1, $text, $style + $ink);
            for ($column = 2; $column <= $lastColumn; $column++) {
                $sheet->cell($line, $column, '', $style + $ink);
            }
            $sheet->merge($line, 1, $line, $lastColumn)->height($line, $height);
        }
    }

    /** A section heading: small brand caps with a hairline rule under the block. */
    private static function section(Sheet $sheet, int $row, string $title): int
    {
        $sheet->cell($row, 1, $title, self::sectionStyle());
        for ($column = 2; $column <= 9; $column++) {
            $sheet->cell($row, $column, '', self::sectionStyle());
        }
        $sheet->height($row, 22);

        return $row + 1;
    }

    /**
     * Four figures on one soft band: bars to buy (the loud one), utilisation,
     * offcut, mass bought. Equal widths, one fill, so it reads as a single strip
     * of numbers rather than as four unrelated boxes.
     *
     * The mass shown is the mass of the **bars bought**, because that is what is
     * ordered and paid for; the mass of the pieces cut out of them is smaller and
     * gets its own reconciliation table further down. Showing only the piece
     * mass reads as if that were the delivery weight.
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
            }
            // The last row of the band is a thin tail of the same tint, so the
            // numbers sit inside a band instead of on a hard edge.
            $sheet->cell($row + 2, $left, '', ['fill' => Palette::BRAND_SOFT]);
            for ($column = $left + 1; $column <= $right; $column++) {
                $sheet->cell($row + 2, $column, '', ['fill' => Palette::BRAND_SOFT]);
            }

            $sheet->merge($row, $left, $row, $right);
            $sheet->merge($row + 1, $left, $row + 1, $right);
            $sheet->merge($row + 2, $left, $row + 2, $right);
        }

        // One line under the band ties the four numbers together, so nobody has
        // to guess what "utilisation" is a share of.
        $sheet->cell(
            $row + 3,
            1,
            sprintf(
                '%s · %s pieces · %s m of bar bought · %s m reusable · %s m scrap',
                self::optimalityText($plan),
                self::thousands((int) ($totals['pieces'] ?? 0)),
                self::metres((int) ($totals['total_consumption_mm'] ?? 0)),
                self::metres((int) ($totals['reusable_offcut_mm'] ?? 0)),
                self::metres((int) ($totals['scrap_mm'] ?? 0))
            ),
            ['size' => 9, 'color' => Palette::MUTED]
        );
        for ($column = 2; $column <= 9; $column++) {
            $sheet->cell($row + 3, $column, '', ['size' => 9, 'color' => Palette::MUTED]);
        }
        $sheet->merge($row + 3, 1, $row + 3, 9)->height($row + 3, 18);
        $sheet->height($row + 4, 6);
    }

    /**
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $totals
     */
    private static function factBlock(Sheet $sheet, array $plan, array $totals, int $row): int
    {
        $params = is_array($plan['params'] ?? null) ? $plan['params'] : [];

        $row = self::section($sheet, $row, 'THE ORDER');

        $facts = [
            ['Schedule file', (string) ($plan['filename'] ?? '')],
            ['Plan id', (string) ($plan['id'] ?? '')],
            [
                'Cutting rules',
                sprintf(
                    '%d mm end trim per bar · %d mm saw kerf per cut · offcuts under %d mm are scrap · bars of %s mm',
                    (int) ($params['trim_mm'] ?? 0),
                    (int) ($params['kerf_mm'] ?? 0),
                    (int) ($params['min_reusable_offcut_mm'] ?? 0),
                    self::thousands((int) ($plan['stock_len_mm'] ?? 0))
                ),
            ],
            ['Optimality', self::optimalityText($plan)],
        ];

        foreach ($facts as [$label, $value]) {
            $sheet->cell($row, 2, $label, ['size' => 9.5, 'color' => Palette::MUTED]);
            $sheet->cell($row, 3, $value, ['size' => 10, 'color' => Palette::INK]);
            $sheet->merge($row, 3, $row, 9)->height($row, 17);
            $row++;
        }

        return $row;
    }

    /**
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $totals
     */
    private static function diameterTable(Sheet $sheet, array $plan, array $totals, int $row): int
    {
        $row = self::section($sheet, $row, 'BY DIAMETER');

        $headers = ['Diameter', 'Bars', 'Pieces', 'Cut (m)', 'Used', 'Min bars', 'Reusable (m)', 'Scrap (m)'];
        foreach ($headers as $index => $text) {
            $sheet->cell($row, 2 + $index, $text, self::headerStyle() + ['align' => $index === 0 ? 'left' : 'right']);
        }
        $sheet->height($row, 24);
        $row++;

        foreach (self::groups($plan) as $group) {
            $style = self::dataStyle();
            $sheet->cell($row, 2, sprintf('Ø%d  %s', (int) ($group['diameter'] ?? 0), (string) ($group['grade'] ?? '')), $style);
            $sheet->cell($row, 3, (int) ($group['bars_needed'] ?? 0), $style + ['align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell($row, 4, (int) ($group['pieces'] ?? 0), $style + ['align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell($row, 5, ((int) ($group['useful_mm'] ?? 0)) / 1000, $style + ['align' => 'right', 'numFmt' => '#,##0.00']);
            $sheet->cell($row, 6, ((float) ($group['utilisation_pct'] ?? 0)) / 100, $style + ['align' => 'right', 'numFmt' => '0.0%']);
            $sheet->cell($row, 7, (int) ($group['lower_bound_bars'] ?? 0), $style + ['align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell($row, 8, ((int) ($group['reusable_offcut_mm'] ?? 0)) / 1000, $style + ['align' => 'right', 'numFmt' => '#,##0.00']);
            $sheet->cell($row, 9, ((int) ($group['scrap_mm'] ?? 0)) / 1000, $style + ['align' => 'right', 'numFmt' => '#,##0.00']);
            $sheet->height($row, 17);
            $row++;
        }

        $total = self::totalStyle();
        $sheet->cell($row, 2, 'Total', $total);
        $sheet->cell($row, 3, (int) ($totals['bars_needed'] ?? 0), $total + ['align' => 'right', 'numFmt' => '#,##0']);
        $sheet->cell($row, 4, (int) ($totals['pieces'] ?? 0), $total + ['align' => 'right', 'numFmt' => '#,##0']);
        $sheet->cell($row, 5, ((int) ($totals['useful_mm'] ?? 0)) / 1000, $total + ['align' => 'right', 'numFmt' => '#,##0.00']);
        $sheet->cell($row, 6, ((float) ($totals['utilisation_pct'] ?? 0)) / 100, $total + ['align' => 'right', 'numFmt' => '0.0%']);
        $sheet->cell($row, 7, '', $total);
        $sheet->cell($row, 8, ((int) ($totals['reusable_offcut_mm'] ?? 0)) / 1000, $total + ['align' => 'right', 'numFmt' => '#,##0.00']);
        $sheet->cell($row, 9, ((int) ($totals['scrap_mm'] ?? 0)) / 1000, $total + ['align' => 'right', 'numFmt' => '#,##0.00']);
        $sheet->height($row, 18);

        return $row + 1;
    }

    /**
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $totals
     */
    private static function wasteTable(Sheet $sheet, array $plan, array $totals, int $bought, int $row): int
    {
        $row = self::section($sheet, $row, 'WHERE THE STEEL GOES');

        $sheet->cell($row, 1, '', self::headerStyle());
        $sheet->cell($row, 2, 'Category', self::headerStyle());
        $sheet->cell($row, 3, 'Millimetres', self::headerStyle() + ['align' => 'right']);
        $sheet->cell($row, 4, 'Share of the steel bought', self::headerStyle() + ['align' => 'right']);
        $sheet->cell($row, 5, '', self::headerStyle());
        $sheet->merge($row, 4, $row, 5);
        $sheet->height($row, 24);
        $row++;

        $rows = [
            ['Cut into pieces', (int) ($totals['useful_mm'] ?? 0), Palette::BRAND],
            ['Lost to saw kerf', (int) ($totals['kerf_loss_mm'] ?? 0), null],
            ['Lost to end trim', (int) ($totals['trim_loss_mm'] ?? 0), null],
            ['Reusable offcut', (int) ($totals['reusable_offcut_mm'] ?? 0), Palette::REUSABLE],
            ['Scrap', (int) ($totals['scrap_mm'] ?? 0), Palette::SCRAP],
        ];

        foreach ($rows as [$label, $millimetres, $swatch]) {
            $style = self::dataStyle();
            // A thin swatch in the margin column ties the row to the colour it
            // has on the bar drawings.
            $sheet->cell($row, 1, '', $swatch === null ? [] : ['fill' => $swatch]);
            $sheet->cell($row, 2, $label, $style);
            $sheet->cell($row, 3, $millimetres, $style + ['align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell($row, 4, $millimetres / max(1, $bought), $style + ['align' => 'right', 'numFmt' => '0.0%']);
            $sheet->cell($row, 5, '', $style);
            $sheet->merge($row, 4, $row, 5);
            $sheet->height($row, 18);
            $row++;
        }

        // A total row closes the block, so the figures visibly add up to what
        // was bought.
        $total = self::totalStyle();
        $sheet->cell($row, 1, '', $total);
        $sheet->cell($row, 2, 'Steel bought', $total);
        $sheet->cell($row, 3, $bought, $total + ['align' => 'right', 'numFmt' => '#,##0']);
        $sheet->cell($row, 4, 1.0, $total + ['align' => 'right', 'numFmt' => '0.0%']);
        $sheet->cell($row, 5, '', $total);
        $sheet->merge($row, 4, $row, 5);
        $sheet->height($row, 20);

        return $row + 1;
    }

    /** @param array<string,mixed> $plan */
    private static function legendTable(Sheet $sheet, array $plan, int $row): int
    {
        $row = self::section($sheet, $row, 'COLOUR KEY');

        $sheet->cell($row, 2, 'Cut length', self::headerStyle());
        $sheet->cell($row, 3, 'Pieces', self::headerStyle() + ['align' => 'right']);
        $sheet->cell($row, 4, 'Diameters', self::headerStyle());
        $sheet->height($row, 20);
        $row++;

        foreach (self::lengths($plan) as $length) {
            $sheet->cell($row, 1, '', ['fill' => $length['colour']]);
            $sheet->cell($row, 2, $length['length'], self::dataStyle() + ['numFmt' => '#,##0" mm"']);
            $sheet->cell($row, 3, $length['pieces'], self::dataStyle() + ['align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell($row, 4, implode(' ', array_map(static fn (int $d): string => 'Ø' . $d, $length['diameters'])), self::dataStyle());
            $sheet->height($row, 17);
            $row++;
        }

        foreach ([[Palette::REUSABLE, 'Reusable offcut'], [Palette::SCRAP, 'Scrap']] as $index => [$colour, $label]) {
            $line = $row + $index;
            $sheet->cell($line, 1, '', ['fill' => $colour]);
            $sheet->cell($line, 2, $label, self::dataStyle() + ['color' => Palette::MUTED]);
            $sheet->cell($line, 4, '', self::dataStyle());
            $sheet->height($line, 17);
        }

        return $row + 2;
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

        // One sentence explains how to read the sheet: the drawing is the part
        // that is not obvious from the numbers.
        $sheet->cell(4, 1, 'One row per stock bar. The strip reads left → right in cutting order: cut lengths in their colours (key on the Summary sheet), grey is end trim or saw kerf, pale green a reusable offcut, pale red scrap.', ['size' => 9, 'color' => Palette::MUTED, 'wrap' => true]);
        $sheet->merge(4, 1, 4, $lastCol)->height(4, 24);
        $sheet->height(5, 8);

        $row = 6;
        foreach (self::groups($plan) as $group) {
            $diameter = (int) ($group['diameter'] ?? 0);
            $bars = self::bars($group);

            $sheet->cell(
                $row,
                1,
                sprintf(
                    'Ø%d  %s — %s bars · %s pieces · %.1f %% used · minimum is %d · %s',
                    $diameter,
                    (string) ($group['grade'] ?? 'grade not given'),
                    self::thousands((int) ($group['bars_needed'] ?? 0)),
                    self::thousands((int) ($group['pieces'] ?? 0)),
                    (float) ($group['utilisation_pct'] ?? 0),
                    (int) ($group['lower_bound_bars'] ?? 0),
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
