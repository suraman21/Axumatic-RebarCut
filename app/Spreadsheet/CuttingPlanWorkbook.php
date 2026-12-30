<?php

declare(strict_types=1);

namespace App\Spreadsheet;

use App\Job\PlanText;
use App\Job\PlanSummary;

/**
 * The cutting plan as a workbook in one house style: a green dashboard.
 *
 * The look is fixed and shared by all four sheets (ADR-0030, and the reference
 * `Rebar_Cutting_Plan_Styled_Final_v3.xlsx` the operator supplied):
 *
 *  - **A four-row header on every sheet.** Brand kicker on the dark band, the
 *    sheet title at 24 pt, a mint context line, then one sentence in a quiet
 *    band. A sheet is recognisable before it is read.
 *  - **The answer, then the gauge.** The title band carries `94.6% used` in the
 *    corner; the four KPI cards sit on mint tiles under the answer line.
 *  - **Two header languages.** A section is a brand tile with white caps; a
 *    table's column headings are a mid-green band. Nothing else is a heading.
 *  - **Zebra, not grid.** Data rows alternate white and mint-grey; every cell in
 *    the used range carries the same hairline box, so a table reads as a table
 *    and the page never shows a stray gridline.
 *  - **Colour means one thing.** A cut length is a colour on the drawn bar, in
 *    the colour key and in the Summary. Green is steel you keep, red is steel
 *    you lose, and the brand green is structure.
 *
 * Numbers come from the stored, verified plan (`ResultValidator`); the drawing is
 * derived from `pieces_mm`. Nothing here recomputes steel.
 */
final class CuttingPlanWorkbook
{
    /*
     * The bar layout is *drawn*, not painted: one rectangle per cut, sized in
     * EMU. Cells snap to the column grid, so painting them turns a 2 350 mm
     * piece and a 2 560 mm offcut into the same block and the picture stops
     * being a scale. The numbers below reproduce the reference's geometry: a
     * 64-character column (7 px per character plus 5), 8 px of breathing space
     * at the left, a 15 px bar in a 25 pt row, and no shape thinner than 8 px.
     */

    /** Our column is 64 characters wide: 64 × 7 px + 5 px. */
    private const TRACK_PX = 453;
    /** The bar starts just inside the cell, at the reference's 8 px. */
    private const TRACK_PAD_PX = 8;
    /** A drawn bar is thin on purpose: ink, not a filled row. */
    private const BAR_PX = 15;
    /** Where the bar sits in its row. The reference keeps it high, at 5 px. */
    private const BAR_TOP_PX = 5;
    /** The narrowest tail that is still visible — a 160 mm scrap is 6 px of steel. */
    private const MIN_RUN_PX = 8;
    /** EMU per pixel: 1/96 inch. */
    private const EMU = 9525;

    /** Resolution of the PDF's cell-drawn bar. 48 cells is legible on A4. */
    public const STRIP_CELLS = 48;

    /* The design's colours, named for their job rather than their hue. */

    /** Banner, section tiles, group bands — the structural green. */
    private const BRAND = '#075B4B';
    /** Brand as text on a light fill: a touch darker than the fill reads clean. */
    private const BRAND_TEXT = '#075B4A';
    /** Column headings: one step lighter than the brand so a table has two tones. */
    private const BAND = '#0F806A';
    /** KPI cards, totals, the balance line. */
    private const CARD = '#E6F3ED';
    /** The context line under the title. */
    private const META = '#E7F2EE';
    /** The answer / description band. */
    private const ANSWER = '#F4F8F6';
    /** The soft panel that holds the "where the steel goes" sentence. */
    private const PANEL = '#ECF5F0';
    /** Every other data row, and the page's breathing space. */
    private const ZEBRA = '#F3F8F5';
    private const WHITE = '#FFFFFF';
    /** Body text, and the quieter greys beside it. */
    private const INK = '#233A32';
    private const MUTED = '#557168';
    private const LABEL = '#587067';
    /** Steel you keep / steel you lose / a warning. */
    private const GOOD = '#16866B';
    private const BAD = '#C65B55';
    private const WARN_FILL = '#F3E7C8';
    private const WARN_TEXT = '#6F5A2E';
    /** Hairlines, the mint edge of a card, and the tail of a drawn bar. */
    private const HAIRLINE = '#CADAD2';
    private const ACCENT = '#9BCDB9';
    /** The track a drawn bar sits on: the layout column's own soft fill. */
    private const TRACK = '#F0F4F2';
    /** The box round the track, one step off the hairline so it reads as a field. */
    private const TRACK_EDGE = '#D9E5E0';
    /** The one typeface pair the whole workbook uses. */
    private const FONT_BODY = StyleBook::FONT;
    private const FONT_DISPLAY = StyleBook::FONT_DISPLAY;

    /** Summary grid: A is the swatch/margin column, B..I carry data. */
    private const SUMMARY_WIDTHS = [1 => 18, 2 => 27, 3 => 12, 4 => 12, 5 => 14, 6 => 13, 7 => 30, 8 => 13.5, 9 => 13.5];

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

    /**
     * Every cell in the used range starts here: body type, ink text, centred
     * vertically, inside the hairline box that makes the sheet a table.
     *
     * @return array<string,mixed>
     */
    private static function base(): array
    {
        return [
            'font' => self::FONT_BODY,
            'size' => 10,
            'color' => self::INK,
            'valign' => 'center',
            'border' => 'all',
            'borderColor' => self::HAIRLINE,
        ];
    }

    /** @return array<string,mixed> */
    private static function kickerStyle(): array
    {
        return ['bold' => true, 'size' => 10, 'color' => self::WHITE, 'fill' => self::BRAND, 'align' => 'center'] + self::base();
    }

    /** @return array<string,mixed> */
    private static function titleStyle(): array
    {
        return ['font' => self::FONT_DISPLAY, 'bold' => true, 'size' => 24, 'color' => self::WHITE, 'fill' => self::BRAND, 'align' => 'left'] + self::base();
    }

    /** @return array<string,mixed> */
    private static function gaugeStyle(): array
    {
        return ['font' => self::FONT_DISPLAY, 'bold' => true, 'size' => 24, 'color' => self::WHITE, 'fill' => self::BRAND, 'align' => 'right'] + self::base();
    }

    /** @return array<string,mixed> */
    private static function metaStyle(): array
    {
        return ['size' => 10, 'color' => self::MUTED, 'fill' => self::META, 'align' => 'left'] + self::base();
    }

    /**
     * The sentence under the title. The Summary's is the answer, so it is bold;
     * on the other three sheets it is a description, and weight is reserved for
     * things that are answers.
     *
     * @return array<string,mixed>
     */
    private static function answerStyle(bool $emphasis = false): array
    {
        return ['bold' => $emphasis, 'size' => 9, 'color' => self::MUTED, 'fill' => self::ANSWER, 'align' => 'left', 'wrap' => true] + self::base();
    }

    /** @return array<string,mixed> a section heading: a brand tile with white caps */
    private static function sectionStyle(): array
    {
        return ['bold' => true, 'size' => 10, 'color' => self::WHITE, 'fill' => self::BRAND, 'align' => 'left'] + self::base();
    }

    /** @return array<string,mixed> a table's column headings */
    private static function headerStyle(): array
    {
        // No wrapping: a column heading is one line, and the design keeps the
        // cell narrow, so `CUT TOTAL (mm)` is clipped rather than stacked into a
        // two-line header that overflows a 28 pt row.
        return ['bold' => true, 'size' => 9, 'color' => self::WHITE, 'fill' => self::BAND, 'align' => 'center'] + self::base();
    }

    /** @return array<string,mixed> */
    private static function cardLabelStyle(): array
    {
        return [
            'bold' => true,
            'size' => 9,
            'color' => self::LABEL,
            'fill' => self::CARD,
            'align' => 'center',
            'borderColor' => self::ACCENT,
        ] + self::base();
    }

    /** @return array<string,mixed> */
    private static function cardValueStyle(string $format): array
    {
        return [
            'font' => self::FONT_DISPLAY,
            'bold' => true,
            'size' => 20,
            'color' => self::BRAND_TEXT,
            'fill' => self::CARD,
            'align' => 'center',
            'numFmt' => $format,
            'borderColor' => self::ACCENT,
        ] + self::base();
    }

    /** @return array<string,mixed> a data row; `$tint` is the zebra stripe */
    private static function dataStyle(bool $tint = false): array
    {
        return ($tint ? ['fill' => self::ZEBRA] : ['fill' => self::WHITE]) + self::base();
    }

    /** @return array<string,mixed> */
    private static function totalStyle(): array
    {
        return ['bold' => true, 'size' => 10, 'color' => self::BRAND_TEXT, 'fill' => self::CARD] + self::base();
    }

    /** @return array<string,mixed> */
    private static function mutedStyle(): array
    {
        return ['size' => 8, 'color' => self::LABEL, 'fill' => self::ZEBRA, 'align' => 'left', 'wrap' => true] + self::base();
    }

    /* ---------------------------------------------------------- shared rows -- */

    /**
     * The four rows every sheet opens with: kicker, title (and the gauge), the
     * context line, then one sentence saying what the sheet is for.
     */
    private static function header(Sheet $sheet, int $last, string $title, string $meta, string $description, string $gauge = '', bool $emphasis = false): void
    {
        self::band($sheet, 1, $last, 'AXUMATIC REBARCUT', self::kickerStyle(), 24);

        // The title takes the left of the band; the gauge takes the right when
        // there is one, because it is the number the document exists to state.
        $split = $gauge === '' ? $last : 6;
        $sheet->cell(2, 1, $title, self::titleStyle());
        self::fillRow($sheet, 2, 2, $split, self::titleStyle());
        $sheet->merge(2, 1, 2, $split);

        if ($gauge !== '') {
            $sheet->cell(2, $split + 1, $gauge, self::gaugeStyle());
            self::fillRow($sheet, 2, $split + 2, $last, self::gaugeStyle());
            $sheet->merge(2, $split + 1, 2, $last);
        }
        $sheet->height(2, 42);

        self::band($sheet, 3, $last, $meta, self::metaStyle(), 23);
        self::band($sheet, 4, $last, $description, self::answerStyle($emphasis), 32);
    }

    /** One full-width line: merge it, style every cell in it, set its height. */
    private static function band(Sheet $sheet, int $row, int $last, string $text, array $style, float $height): void
    {
        $sheet->cell($row, 1, $text, $style);
        self::fillRow($sheet, $row, 2, $last, $style);
        $sheet->merge($row, 1, $row, $last)->height($row, $height);
    }

    /** Paint a run of empty cells, which is how every band and strip is built. */
    private static function fillRow(Sheet $sheet, int $row, int $from, int $to, array $style): void
    {
        for ($column = $from; $column <= $to; $column++) {
            $sheet->cell($row, $column, '', $style);
        }
    }

    /** A branded section heading, and the row after it. */
    private static function section(Sheet $sheet, int $row, int $last, string $title): int
    {
        self::band($sheet, $row, $last, $title, self::sectionStyle(), 24);

        return $row + 1;
    }

    /** The gap between two blocks: a short tinted row, carrying no content. */
    private static function spacer(Sheet $sheet, int $row, int $last, float $height): int
    {
        self::fillRow($sheet, $row, 1, $last, ['fill' => self::ZEBRA] + self::base());
        $sheet->height($row, $height);

        return $row + 1;
    }

    /* ------------------------------------------------------------ summary --- */

    /**
     * One screen of answer, one table, one key, three lines of small print.
     *
     * Area, not repetition, is what makes a report readable: the Summary answers
     * "how many bars do I buy and how are they cut" and hands every second
     * question to its own sheet (the bar-by-bar list to `Cutting plan`, the
     * remainders to `Offcuts`).
     *
     * @param array<string,mixed> $plan
     */
    private static function summarySheet(Xlsx $book, array $plan): void
    {
        $sheet = $book->sheet('Summary', ['rows' => 26, 'cols' => 9]);
        $sheet->widths(self::SUMMARY_WIDTHS)->printSetup('portrait');

        $totals = self::totals($plan);
        $stock = (int) ($plan['stock_len_mm'] ?? 0);

        self::header(
            $sheet,
            9,
            'Cutting plan',
            sprintf(
                '%s · %s mm stock · %s',
                (string) ($plan['filename'] ?? ''),
                self::thousands($stock),
                self::when((string) ($plan['created_at'] ?? ''))
            ),
            (string) ($plan['answer'] ?? ''),
            number_format((float) ($totals['utilisation_pct'] ?? 0), 1) . '% used',
            // The answer is the one sentence on the sheet that carries weight.
            true
        );

        $row = self::spacer($sheet, 5, 9, 8);
        $row = self::kpiCards($sheet, $plan, $totals, $row);
        // Two nine-point gaps in the design are one eighteen-point gap here: the
        // eye cannot tell them apart and the Summary gains the row it needs.
        $row = self::spacer($sheet, $row, 9, 18);
        $row = self::steelPanel($sheet, $plan, $totals, $row, 9);
        $row = self::spacer($sheet, $row, 9, 8);
        $row = self::diameterTable($sheet, $plan, $totals, $row, 9);

        // A plan built from part of a workbook says so in the workbook too, and a
        // missing grade is an assumption about the drawing, not a layout detail:
        // both get the warning band, and only when there is something to say.
        $note = trim(implode('  ', array_filter([
            ($coverage = PlanText::coverageNote($plan)) !== '' ? 'Partial  ' . $coverage : '',
            ($grade = PlanText::gradeNote($plan)) !== '' ? 'Note  ' . $grade : '',
        ])));
        if ($note !== '') {
            self::band($sheet, $row, 9, $note, ['size' => 9, 'color' => self::WARN_TEXT, 'fill' => self::WARN_FILL, 'align' => 'left', 'wrap' => true] + self::base(), 35);
            $row++;
        }

        $row = self::spacer($sheet, $row, 9, 8);
        $row = self::colourKey($sheet, $plan, $row, 9);
        // No blank line between the key and the small print: the Summary is one
        // screen by contract, and a spacer is a row that says nothing.
        self::footnotes($sheet, $plan, $totals, $row, 9);
    }

    /**
     * Four figures on mint tiles: bars to buy, utilisation, reusable offcut,
     * mass bought. Equal tiles, one fill, one mint edge — a strip of numbers
     * rather than four unrelated boxes.
     *
     * The mass shown is the mass of the **bars bought**, because that is what is
     * ordered and paid for; the mass of the pieces is in the sentence below.
     *
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $totals
     */
    private static function kpiCards(Sheet $sheet, array $plan, array $totals, int $row): int
    {
        $cards = [
            ['Bars to buy', (int) ($totals['bars_needed'] ?? 0), '0'],
            ['Steel utilisation', ((float) ($totals['utilisation_pct'] ?? 0)) / 100, '0.0%'],
            ['Reusable offcut', ((int) ($totals['reusable_offcut_mm'] ?? 0)) / 1000, '0.00" m"'],
            ['Steel bought', self::stockWeightKg($plan, $totals), '0.0" kg"'],
        ];

        // Four tiles across nine columns: two each, the last one wider because it
        // carries a unit.
        $spans = [[1, 2], [3, 4], [5, 6], [7, 9]];
        $sheet->height($row, 23);
        $sheet->height($row + 1, 36);

        foreach ($cards as $index => [$label, $value, $format]) {
            [$left, $right] = $spans[$index];

            $sheet->cell($row, $left, $label, self::cardLabelStyle());
            $sheet->cell($row + 1, $left, $value, self::cardValueStyle($format));
            self::fillRow($sheet, $row, $left + 1, $right, self::cardLabelStyle());
            self::fillRow($sheet, $row + 1, $left + 1, $right, self::cardValueStyle($format));

            $sheet->merge($row, $left, $row, $right);
            $sheet->merge($row + 1, $left, $row + 1, $right);
        }

        return $row + 2;
    }

    /**
     * Where the steel goes, in one sentence on a soft panel: the split between
     * pieces, reusable offcut, scrap and sawdust, and the two masses.
     *
     * This was a stacked bar of nine filled cells. It is a sentence here because
     * the design's columns are not equal (18/27/12/12/14/13/30): a bar drawn
     * across them would show a 1.1 % scrap segment wider than the 3.9 % offcut
     * beside it. A picture that lies about proportion is worse than a line that
     * states it — and the utilisation bar next to each percentage in the table
     * below is measured, because that one is 20 characters wide on purpose.
     *
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $totals
     */
    private static function steelPanel(Sheet $sheet, array $plan, array $totals, int $row, int $last): int
    {
        $cut = (float) ($totals['useful_mm'] ?? 0);
        $reusable = (float) ($totals['reusable_offcut_mm'] ?? 0);
        $scrap = (float) ($totals['scrap_mm'] ?? 0);
        $lost = (float) ($totals['kerf_loss_mm'] ?? 0) + (float) ($totals['trim_loss_mm'] ?? 0);
        $whole = max(1.0, $cut + $reusable + $scrap + $lost);

        $share = static fn (float $millimetres): string => number_format($millimetres / $whole * 100, 1) . '%';
        $segments = [];
        foreach ([
            ['cut into pieces', $cut],
            ['reusable offcut', $reusable],
            ['scrap', $scrap],
            ['kerf and trim', $lost],
        ] as [$label, $millimetres]) {
            // A segment with no mass is left out of the sentence: "scrap 0.0 %"
            // is noise, and this plan being clean is the point.
            if ($millimetres > 0) {
                $segments[] = $label . ' ' . $share($millimetres);
            }
        }

        // The panel is two rows: quiet space, then the sentence. The space is
        // what makes it read as a panel rather than as another table row.
        self::fillRow($sheet, $row, 1, $last, ['fill' => self::PANEL] + self::base());
        $sheet->height($row, 12);

        self::band(
            $sheet,
            $row + 1,
            $last,
            sprintf(
                'Where the steel goes  %s  ·  %s kg bought · %s kg of it cut into pieces',
                implode(' · ', $segments),
                self::kg(self::stockWeightKg($plan, $totals)),
                self::kg((float) ($totals['weight_kg'] ?? 0))
            ),
            ['bold' => true, 'size' => 9, 'color' => self::BRAND_TEXT, 'fill' => self::PANEL, 'align' => 'left', 'wrap' => true] + self::base(),
            30
        );

        return $row + 2;
    }

    /**
     * Bars per diameter, and nothing else: the per-diameter scrap, reusable and
     * minimum columns were four more numbers doing no work — the panel above and
     * the Offcuts sheet already say it.
     *
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $totals
     */
    private static function diameterTable(Sheet $sheet, array $plan, array $totals, int $row, int $last): int
    {
        $row = self::section($sheet, $row, $last, 'BARS BY DIAMETER');

        $headers = ['', 'Diameter', 'Bars', 'Pieces', 'Cut (m)', 'Used', ''];
        foreach ($headers as $index => $text) {
            $sheet->cell($row, 1 + $index, $text, self::headerStyle());
        }
        for ($column = count($headers) + 1; $column <= $last; $column++) {
            $sheet->cell($row, $column, '', self::headerStyle());
        }
        $sheet->height($row, 28);
        $row++;

        foreach (self::groups($plan) as $index => $group) {
            $style = self::dataStyle($index % 2 === 1);
            $sheet->cell($row, 1, '', $style);
            $sheet->cell($row, 2, sprintf('Ø%d  %s', (int) ($group['diameter'] ?? 0), PlanText::grade($group['grade'] ?? '')), $style);
            $sheet->cell($row, 3, (int) ($group['bars_needed'] ?? 0), ['align' => 'center', 'numFmt' => '#,##0'] + $style);
            $sheet->cell($row, 4, (int) ($group['pieces'] ?? 0), ['align' => 'center', 'numFmt' => '#,##0'] + $style);
            $sheet->cell($row, 5, ((int) ($group['useful_mm'] ?? 0)) / 1000, ['align' => 'center', 'numFmt' => '#,##0.00'] + $style);
            $sheet->cell($row, 6, ((float) ($group['utilisation_pct'] ?? 0)) / 100, ['align' => 'center', 'numFmt' => '0.0%'] + $style);
            // The same number as a bar: a column of percentages is read, this is
            // seen. Block characters, not a chart part — see usageBar().
            $sheet->cell($row, 7, self::usageBar((float) ($group['utilisation_pct'] ?? 0)), ['size' => 8, 'color' => self::BRAND_TEXT, 'align' => 'left'] + $style);
            for ($column = 8; $column <= $last; $column++) {
                $sheet->cell($row, $column, '', $style);
            }
            $sheet->height($row, 25);
            $row++;
        }

        $total = self::totalStyle();
        $sheet->cell($row, 1, '', $total);
        $sheet->cell($row, 2, 'Total', $total);
        $sheet->cell($row, 3, (int) ($totals['bars_needed'] ?? 0), ['align' => 'center', 'numFmt' => '#,##0'] + $total);
        $sheet->cell($row, 4, (int) ($totals['pieces'] ?? 0), ['align' => 'center', 'numFmt' => '#,##0'] + $total);
        $sheet->cell($row, 5, ((int) ($totals['useful_mm'] ?? 0)) / 1000, ['align' => 'center', 'numFmt' => '#,##0.00'] + $total);
        $sheet->cell($row, 6, ((float) ($totals['utilisation_pct'] ?? 0)) / 100, ['align' => 'center', 'numFmt' => '0.0%'] + $total);
        $sheet->cell($row, 7, self::usageBar((float) ($totals['utilisation_pct'] ?? 0)), ['size' => 8, 'bold' => true, 'color' => self::BRAND_TEXT, 'align' => 'left'] + $total);
        for ($column = 8; $column <= $last; $column++) {
            $sheet->cell($row, $column, '', $total);
        }
        $sheet->height($row, 25);

        return $row + 1;
    }

    /**
     * The colour key: a solid swatch in the margin column, the length beside it,
     * one line per cut length. Grey, green and red are named on the cutting
     * sheet, next to the drawing that uses them.
     *
     * @param array<string,mixed> $plan
     */
    private static function colourKey(Sheet $sheet, array $plan, int $row, int $last): int
    {
        $row = self::section($sheet, $row, $last, 'COLOUR KEY');

        foreach (self::lengths($plan) as $length) {
            $sheet->cell($row, 1, '', ['fill' => $length['colour']] + self::base());
            $sheet->cell(
                $row,
                2,
                sprintf(
                    '%s mm  ·  %d pieces  ·  %s',
                    self::thousands($length['length']),
                    $length['pieces'],
                    implode(' ', array_map(static fn (int $d): string => 'Ø' . $d, $length['diameters']))
                ),
                ['size' => 9, 'align' => 'left', 'fill' => self::WHITE] + self::base()
            );
            self::fillRow($sheet, $row, 3, $last, ['fill' => self::WHITE] + self::base());
            $sheet->height($row, 22);
            $row++;
        }

        return $row;
    }

    /**
     * Three lines instead of three tables: the balance, the rules the plan was
     * cut under, and what has and has not been verified (ADR-0011).
     *
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $totals
     */
    private static function footnotes(Sheet $sheet, array $plan, array $totals, int $row, int $last): void
    {
        $params = is_array($plan['params'] ?? null) ? $plan['params'] : [];

        self::band(
            $sheet,
            $row,
            $last,
            sprintf(
                'Balance  %s m bought = %s m cut + %s m reusable + %s m scrap + %s m kerf + %s m trim',
                self::metres((int) ($totals['total_consumption_mm'] ?? 0)),
                self::metres((int) ($totals['useful_mm'] ?? 0)),
                self::metres((int) ($totals['reusable_offcut_mm'] ?? 0)),
                self::metres((int) ($totals['scrap_mm'] ?? 0)),
                self::metres((int) ($totals['kerf_loss_mm'] ?? 0)),
                self::metres((int) ($totals['trim_loss_mm'] ?? 0))
            ),
            ['bold' => true, 'size' => 9, 'color' => self::BRAND_TEXT, 'fill' => self::CARD, 'align' => 'left', 'wrap' => true] + self::base(),
            30
        );

        self::band(
            $sheet,
            $row + 1,
            $last,
            sprintf(
                'Rules  %d mm end trim · %d mm saw kerf · offcuts under %d mm are scrap · nominal mass d²/162 kg per metre · plan %s',
                (int) ($params['trim_mm'] ?? 0),
                (int) ($params['kerf_mm'] ?? 0),
                (int) ($params['min_reusable_offcut_mm'] ?? 0),
                substr((string) ($plan['id'] ?? ''), 0, 12)
            ),
            self::mutedStyle(),
            30
        );

        self::band(
            $sheet,
            $row + 2,
            $last,
            sprintf(
                'Verified  calculation checked — every bar re-derives from its cut list. Optimisation %s — the bar count is %s. '
                . 'Your check — cut lengths, bending allowances and bar shapes come from your schedule, not from this tool.',
                self::proven($plan) ? 'proven' : 'best found',
                self::proven($plan) ? 'at its certified minimum' : 'the best found, not proven minimal'
            ),
            ['size' => 9, 'bold' => true, 'color' => self::BRAND_TEXT, 'fill' => self::PANEL, 'align' => 'left', 'wrap' => true] + self::base(),
            32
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
        $last = 7;

        $sheet = $book->sheet('Cutting plan', ['rows' => 40, 'cols' => $last]);
        $sheet->widths([1 => 9, 2 => 40, 3 => 9, 4 => 15, 5 => 16, 6 => 17, 7 => 64])
            ->printSetup('landscape');

        $totals = self::totals($plan);

        self::header(
            $sheet,
            $last,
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
            ),
            sprintf(
                'Each bar is drawn to scale in the last column: one block per cut, in the Summary colour key, and a tail '
                . 'that is green for reusable offcut or red for scrap. Every block carries a white edge, so equal pieces '
                . 'never merge into one. Scale is proportional to the %s mm stock.',
                self::thousands($stock)
            )
        );

        $row = self::spacer($sheet, 5, $last, 8);
        // Bars are numbered across the whole sheet, not per diameter: a shape
        // name has to be unique inside the drawing, and "Bar 1" twice is two
        // blocks the selection pane cannot tell apart.
        $drawn = 0;

        foreach (self::groups($plan) as $groupsSeen => $group) {
            $diameter = (int) ($group['diameter'] ?? 0);
            $bars = self::bars($group);

            if ($groupsSeen > 0) {
                $row = self::spacer($sheet, $row, $last, 8);
            }

            self::band(
                $sheet,
                $row,
                $last,
                sprintf(
                    'Ø%d  %s  ·  %s bars  ·  %.1f %% used  ·  %s',
                    $diameter,
                    PlanText::grade($group['grade'] ?? ''),
                    self::thousands((int) ($group['bars_needed'] ?? 0)),
                    (float) ($group['utilisation_pct'] ?? 0),
                    self::humanLabel((string) ($group['optimality'] ?? ''))
                ),
                self::sectionStyle(),
                24
            );
            $row++;

            $headers = ['BAR #', 'CUT LIST (mm)', 'PIECES', 'CUT TOTAL (mm)', 'REMAINDER (mm)', 'OFFCUT STATUS'];
            foreach ($headers as $index => $text) {
                $sheet->cell($row, $index + 1, $text, self::headerStyle());
            }
            $sheet->cell(
                $row,
                7,
                sprintf('BAR LAYOUT • %s mm STOCK • PROPORTIONAL SCALE', self::thousands($stock)),
                self::headerStyle()
            );
            $sheet->height($row, 28);
            $row++;

            foreach ($bars as $index => $bar) {
                $pieces = array_map(static fn (mixed $piece): int => (int) $piece, $bar['pieces_mm'] ?? []);
                // Alternating tint every other bar: a 52-row list is easier to
                // follow across from the numbers to the drawing.
                $style = self::dataStyle($index % 2 === 0);

                $sheet->cell($row, 1, $index + 1, ['align' => 'center'] + $style);
                $sheet->cell($row, 2, implode(' + ', $pieces) ?: '—', ['align' => 'left'] + $style);
                $sheet->cell($row, 3, count($pieces), ['align' => 'center', 'numFmt' => '0'] + $style);
                $sheet->cell($row, 4, array_sum($pieces), ['align' => 'center', 'numFmt' => '#,##0'] + $style);
                $sheet->cell($row, 5, (int) ($bar['remainder_mm'] ?? 0), ['align' => 'center', 'numFmt' => '#,##0'] + $style);
                $sheet->cell(
                    $row,
                    6,
                    !empty($bar['reusable']) ? 'reusable' : 'scrap',
                    [
                        'bold' => true,
                        'size' => 9,
                        'color' => !empty($bar['reusable']) ? self::GOOD : self::BAD,
                        'align' => 'center',
                    ] + $style
                );

                // The track: a soft field the full width of the column, so a
                // short bar still shows how much steel it left on the rack.
                $sheet->cell($row, 7, '', ['fill' => self::TRACK, 'border' => 'all', 'borderColor' => self::TRACK_EDGE] + $style);
                self::drawBar($sheet, $row, 7, $stock, self::segments($bar, $stock, $lengths), ++$drawn);
                $sheet->height($row, 25);
                $row++;
            }

            $total = self::totalStyle();
            $sheet->cell($row, 1, '', $total);
            $sheet->cell($row, 2, sprintf('Total for Ø%d', $diameter), ['align' => 'left'] + $total);
            $sheet->cell($row, 3, (int) ($group['pieces'] ?? 0), ['align' => 'center', 'numFmt' => '0'] + $total);
            $sheet->cell($row, 4, (int) ($group['useful_mm'] ?? 0), ['align' => 'center', 'numFmt' => '#,##0'] + $total);
            $sheet->cell($row, 5, (int) ($group['reusable_offcut_mm'] ?? 0) + (int) ($group['scrap_mm'] ?? 0), ['align' => 'center', 'numFmt' => '#,##0'] + $total);
            $sheet->cell($row, 6, '', $total);
            $sheet->cell($row, 7, '', $total);
            $sheet->height($row, 24);
            $row++;
        }

        // Rows 1–3 stay put while the bar list scrolls: the banner is the sheet's
        // title, and a title that scrolls away is a header you have to remember.
        $sheet->freeze(3);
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

        $sheet = $book->sheet('Patterns', ['rows' => 30, 'cols' => 7]);
        $sheet->widths([1 => 12, 2 => 34, 3 => 12, 4 => 11, 5 => 15, 6 => 14, 7 => 16])
            ->printSetup('portrait');

        self::header(
            $sheet,
            7,
            'Cutting patterns',
            sprintf(
                '%d %s · %s bars',
                count($patterns),
                count($patterns) === 1 ? 'pattern' : 'patterns',
                self::thousands($bars)
            ),
            'One row per distinct way a bar is cut. Cut every bar of a pattern in one run: fewer saw set-ups than working bar by bar.'
        );

        $sheet->height(5, 8);
        self::fillRow($sheet, 5, 1, 7, ['fill' => self::ZEBRA] + self::base());

        // "Pcs/bar" and "Bars" side by side must not be misread as totals: one is
        // what comes off a bar, the other is how many bars use this pattern.
        $headers = ['Ø', 'Cut list (mm)', 'Pcs/bar', 'Bars', 'Used (mm)', 'Left (mm)', 'Offcut'];
        $row = 6;
        foreach ($headers as $index => $text) {
            $sheet->cell($row, $index + 1, $text, self::headerStyle());
        }
        $sheet->height($row, 28);
        $row++;

        $cutTotal = 0;
        foreach ($patterns as $index => $pattern) {
            $style = self::dataStyle($index % 2 === 0);
            $sheet->cell($row, 1, sprintf('Ø%d', $pattern['diameter']), ['align' => 'center'] + $style);
            $sheet->cell($row, 2, self::patternText($pattern['pieces']), ['align' => 'left'] + $style);
            $sheet->cell($row, 3, count($pattern['pieces']), ['align' => 'center'] + $style);
            $sheet->cell($row, 4, $pattern['count'], ['align' => 'center'] + $style);
            $sheet->cell($row, 5, $pattern['used'], ['align' => 'center', 'numFmt' => '#,##0'] + $style);
            $sheet->cell($row, 6, $pattern['remainder'], ['align' => 'center', 'numFmt' => '#,##0'] + $style);
            $sheet->cell(
                $row,
                7,
                $pattern['reusable'] ? 'reusable' : 'scrap',
                [
                    'bold' => true,
                    'size' => 9,
                    'color' => $pattern['reusable'] ? self::GOOD : self::BAD,
                    'align' => 'left',
                ] + $style
            );
            $sheet->height($row, 25);
            $cutTotal += $pattern['used'] * $pattern['count'];
            $row++;
        }

        $total = self::totalStyle();
        $sheet->cell($row, 1, '', $total);
        $sheet->cell($row, 2, sprintf('Total · %s bars', self::thousands($bars)), ['align' => 'left'] + $total);
        // "Pcs/bar" is a rate, not a quantity: a total of it would be a number
        // with no meaning, so the total row leaves it empty.
        $sheet->cell($row, 3, '', $total);
        $sheet->cell($row, 4, $bars, ['align' => 'center'] + $total);
        $sheet->cell($row, 5, $cutTotal, ['align' => 'center', 'numFmt' => '#,##0'] + $total);
        $sheet->cell($row, 6, '', $total);
        $sheet->cell($row, 7, '', $total);
        $sheet->height($row, 24);

        $sheet->freeze(6);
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
        $sheet = $book->sheet('Offcuts', ['rows' => 30, 'cols' => 4]);
        $sheet->widths([1 => 19, 2 => 11, 3 => 15, 4 => 31])->printSetup('portrait');

        $totals = self::totals($plan);

        self::header(
            $sheet,
            4,
            'Offcuts and scrap',
            sprintf(
                '%s m reusable · %s m scrap',
                self::metres((int) ($totals['reusable_offcut_mm'] ?? 0)),
                self::metres((int) ($totals['scrap_mm'] ?? 0))
            ),
            'Grouped by diameter, longest first. Take the reusable lengths back to the rack: they are the cheapest steel on site.'
        );

        $sheet->height(5, 8);
        self::fillRow($sheet, 5, 1, 4, ['fill' => self::ZEBRA] + self::base());

        $row = 6;
        foreach (self::groups($plan) as $groupsSeen => $group) {
            if ($groupsSeen > 0) {
                // A white gap between two diameters: the groups are separate
                // lists, not one long table.
                self::fillRow($sheet, $row, 1, 4, ['fill' => self::WHITE] + self::base());
                $sheet->height($row, 12);
                $row++;
            }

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

            self::band($sheet, $row, 4, sprintf('Ø%d  %s', (int) ($group['diameter'] ?? 0), PlanText::grade($group['grade'] ?? '')), self::sectionStyle(), 24);
            $row++;

            foreach (['Offcut (mm)', 'Bars', 'Total (m)', 'Class'] as $index => $text) {
                $sheet->cell($row, $index + 1, $text, self::headerStyle());
            }
            $sheet->height($row, 28);
            $row++;

            $reusableTotal = 0;
            $reusableBars = 0;
            $scrapTotal = 0;
            $scrapBars = 0;
            foreach ($remainders as $index => $remainder) {
                $style = self::dataStyle($index % 2 === 0);
                $sheet->cell($row, 1, $remainder['length'], ['align' => 'center', 'numFmt' => '#,##0'] + $style);
                $sheet->cell($row, 2, $remainder['count'], ['align' => 'center'] + $style);
                $sheet->cell($row, 3, $remainder['length'] * $remainder['count'] / 1000, ['align' => 'center', 'numFmt' => '#,##0.00'] + $style);
                $sheet->cell(
                    $row,
                    4,
                    $remainder['reusable'] ? 'reusable · keep' : 'scrap',
                    [
                        'bold' => true,
                        'size' => 9,
                        'color' => $remainder['reusable'] ? self::GOOD : self::BAD,
                        'align' => 'left',
                    ] + $style
                );
                if ($remainder['reusable']) {
                    $reusableTotal += $remainder['length'] * $remainder['count'];
                    $reusableBars += $remainder['count'];
                } else {
                    $scrapTotal += $remainder['length'] * $remainder['count'];
                    $scrapBars += $remainder['count'];
                }
                $sheet->height($row, 24);
                $row++;
            }

            // Two answers per diameter: what to carry back to the rack, and what
            // to throw in the skip. Anything else on this sheet is detail.
            $summary = [
                ['Keep', $reusableBars, $reusableTotal, 'back to the rack', self::CARD, self::GOOD],
                ['Scrap', $scrapBars, $scrapTotal, 'too short to reuse', self::PANEL, self::BAD],
            ];
            foreach ($summary as [$label, $count, $millimetres, $note, $fill, $colour]) {
                $style = ['bold' => true, 'size' => 9, 'color' => $colour, 'fill' => $fill] + self::base();
                $sheet->cell($row, 1, $label, ['size' => 10] + $style);
                $sheet->cell($row, 2, (int) $count, ['align' => 'right', 'size' => 10] + $style);
                $sheet->cell($row, 3, $millimetres / 1000, ['align' => 'right', 'size' => 10, 'numFmt' => '#,##0.00'] + $style);
                $sheet->cell($row, 4, $note, ['align' => 'left'] + $style);
                $sheet->height($row, 24);
                $row++;
            }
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
     * The PDF draws with filled rectangles, so it needs a bar cut into a fixed
     * grid of cells. The workbook does not: it has real drawing shapes, and the
     * cut lengths are exact there (`segments()`). Both read the same plan, so the
     * picture agrees even though the mechanisms differ.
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

        for ($index = 0; $index < self::STRIP_CELLS; $index++) {
            $from = $index * $slice;
            $to = $from + $slice;
            $midpoint = ($from + $to) / 2;

            if ($midpoint < $trim) {
                $cells[] = ['colour' => Palette::TRIM, 'label' => 'end trim', 'piece' => -1];
                continue;
            }
            if ($midpoint >= $remainderStart) {
                $cells[] = [
                    'colour' => $reusable ? Palette::REUSABLE : Palette::SCRAP,
                    'label' => $reusable ? 'reusable offcut' : 'scrap',
                    'piece' => -2,
                ];
                continue;
            }

            $matched = false;
            foreach ($pieces as $piece) {
                if ($midpoint >= $piece['start'] && $midpoint < $piece['end']) {
                    $cells[] = [
                        'colour' => $lengths[$piece['length']]['colour'] ?? Palette::TRIM,
                        'label' => $piece['length'] . ' mm',
                        'piece' => $piece['index'],
                    ];
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $cells[] = ['colour' => Palette::TRIM, 'label' => 'saw kerf', 'piece' => -3];
            }
        }

        return $cells;
    }

    /**
     * One stock bar as the stretches the drawing needs: every cut in order, then
     * the tail.
     *
     * The spans are cut lengths, not steel edges: trim and kerf are real (the
     * plan costs them) but they are 20 mm and 5 mm, and at this scale a fifth of
     * a millimetre of ink per cut would make a bar of five pieces unreadable.
     * The reference draws the same way, so cut total plus remainder lands on the
     * stock length to the pixel, and every block carries a white outline — which
     * is what stops four equal pieces from merging into one block.
     *
     * @param array<string,mixed> $bar
     * @param array<int,array{colour:string}> $lengths
     * @return list<array{start_mm:int,length_mm:int,colour:string,name:string}>
     */
    public static function segments(array $bar, int $stock, array $lengths): array
    {
        $segments = [];
        $position = 0;
        $number = 0;

        foreach ($bar['pieces_mm'] ?? [] as $piece) {
            $length = (int) $piece;
            $number++;
            $segments[] = [
                'start_mm' => $position,
                'length_mm' => $length,
                'colour' => $lengths[$length]['colour'] ?? Palette::TRIM,
                'name' => sprintf('Cut%d_%dmm', $number, $length),
            ];
            $position += $length;
        }

        $reusable = (bool) ($bar['reusable'] ?? false);
        $tail = max(0, $stock - min($position, $stock));
        if ($tail > 0 || $segments === []) {
            $segments[] = [
                'start_mm' => min($position, $stock),
                'length_mm' => $tail,
                'colour' => $reusable ? Palette::TAIL_REUSABLE : Palette::TAIL_SCRAP,
                'name' => $reusable ? 'reusable_tail' : 'scrap_tail',
            ];
        }

        return $segments;
    }

    /**
     * Draw the segments of one bar into column `$col` of `$row`, at a scale of
     * one stock length = the column's usable width.
     *
     * @param list<array{start_mm:int,length_mm:int,colour:string,name:string}> $segments
     */
    private static function drawBar(Sheet $sheet, int $row, int $col, int $stock, array $segments, int $bar): void
    {
        if ($stock <= 0) {
            return;
        }

        $edge = self::TRACK_PAD_PX * self::EMU;
        $span = (self::TRACK_PX - self::TRACK_PAD_PX) * self::EMU;
        $top = self::BAR_TOP_PX * self::EMU;
        $height = self::BAR_PX * self::EMU;
        $floor = self::MIN_RUN_PX * self::EMU;

        foreach ($segments as $segment) {
            $from = $edge + (int) round($segment['start_mm'] / $stock * $span);
            $to = $edge + (int) round(($segment['start_mm'] + $segment['length_mm']) / $stock * $span);
            // A 160 mm scrap is six pixels of steel and eight of ink. Growing the
            // run, never the start, keeps every other block honest.
            $width = max($floor, $to - $from);
            $sheet->rect(
                $row,
                $col,
                $from,
                $top,
                $width,
                $height,
                $segment['colour'],
                sprintf('Bar%d_%s', $bar, $segment['name'])
            );
        }
    }

    /** @param array<string,mixed> $plan @return list<array<string,mixed>> */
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
     * proportion. Deterministic, printable, and readable in a cell.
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
