<?php

declare(strict_types=1);

namespace App\Spreadsheet;

/**
 * The cutting plan as a workbook a foreman can read without training.
 *
 * Three sheets, each answering one question:
 *
 *  - **Summary** — how many bars, how much steel, where the waste went, and the
 *    colour key used by the drawings.
 *  - **Cutting plan** — one row per stock bar, with the cuts listed left→right
 *    and the same order painted as a 1-D bar: one cell per slice of the bar, so
 *    a full row looks full and a short bar obviously is not.
 *  - **Offcuts** — every remainder that is long enough to reuse, grouped by
 *    diameter and length.
 *
 * Nothing here recomputes the plan: the numbers come from the stored, verified
 * plan (see `ResultValidator`), and the drawing is derived from `pieces_mm`.
 */
final class CuttingPlanWorkbook
{
    /** Resolution of the drawn bar. 48 cells is legible on A4 and on screen. */
    public const STRIP_CELLS = 48;

    /** @param array<string,mixed> $plan the `plan` object from SchedulesApi::plan() */
    public static function build(array $plan): string
    {
        $book = new Xlsx('Axumatic RebarCut');
        self::summarySheet($book, $plan);
        self::cuttingSheet($book, $plan);
        self::offcutSheet($book, $plan);

        return $book->bytes();
    }

    /* ------------------------------------------------------------- shared -- */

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
     * Ten slices of the bar: what is at each position, in order.
     *
     * Returns one entry per strip cell: a palette colour and a tooltip label.
     *
     * @param array<string,mixed> $bar
     * @return list<array{colour:string,label:string}>
     */
    public static function strip(array $bar, int $stock, int $trim, int $kerf, array $lengths): array
    {
        $cells = [];
        $slice = $stock / self::STRIP_CELLS;

        $pieces = [];
        $position = $trim;
        foreach ($bar['pieces_mm'] ?? [] as $piece) {
            $length = (int) $piece;
            $pieces[] = ['start' => $position, 'end' => $position + $length, 'length' => $length];
            $position += $length + $kerf;
        }
        $remainderStart = min($position, $stock);
        $reusable = (bool) ($bar['reusable'] ?? false);

        for ($cell = 0; $cell < self::STRIP_CELLS; $cell++) {
            $from = $cell * $slice;
            $to = $from + $slice;
            $middle = ($from + $to) / 2;

            if ($middle < $trim) {
                $cells[] = ['colour' => Palette::TRIM, 'label' => 'end trim ' . $trim . ' mm'];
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
                $cells[] = ['colour' => $colour, 'label' => $picked['length'] . ' mm'];
                continue;
            }

            if ($middle >= $remainderStart) {
                $cells[] = [
                    'colour' => $reusable ? Palette::REUSABLE : Palette::SCRAP,
                    'label' => ($reusable ? 'reusable offcut ' : 'scrap ') . (int) ($bar['remainder_mm'] ?? 0) . ' mm',
                ];
                continue;
            }

            $cells[] = ['colour' => Palette::TRIM, 'label' => 'saw kerf ' . $kerf . ' mm'];
        }

        return $cells;
    }

    /* ------------------------------------------------------------ summary -- */

    /** @param array<string,mixed> $plan */
    private static function summarySheet(Xlsx $book, array $plan): void
    {
        $sheet = $book->sheet('Summary', ['rows' => 46, 'cols' => 10]);
        $sheet->widths([1 => 26, 2 => 26, 3 => 16, 4 => 14, 5 => 14, 6 => 14, 7 => 14, 8 => 14, 9 => 14, 10 => 16]);

        $totals = self::totals($plan);
        $title = ['bold' => true, 'size' => 16, 'color' => Palette::BRAND];
        $label = ['color' => Palette::MUTED];
        $value = ['bold' => true];
        $big = ['bold' => true, 'size' => 20, 'color' => Palette::BRAND_INK, 'fill' => Palette::BRAND_SOFT];
        $unit = ['color' => Palette::MUTED];

        $sheet->cell(1, 1, 'Axumatic RebarCut — cutting plan', $title);
        $sheet->merge(1, 1, 1, 10)->height(1, 28);

        $sheet->cell(2, 1, 'Answer', $label);
        $sheet->cell(2, 2, (string) ($plan['answer'] ?? ''), ['bold' => true, 'size' => 12]);
        $sheet->merge(2, 2, 2, 10)->height(2, 24);

        $facts = [
            ['Schedule', (string) ($plan['filename'] ?? ''), []],
            ['Planned', self::when((string) ($plan['created_at'] ?? '')), []],
            ['Plan id', (string) ($plan['id'] ?? ''), []],
            ['Stock bar length (mm)', (int) ($plan['stock_len_mm'] ?? 0), ['numFmt' => '#,##0']],
            ['Bars to buy', (int) ($totals['bars_needed'] ?? 0), ['numFmt' => '#,##0']],
            ['Pieces', (int) ($totals['pieces'] ?? 0), ['numFmt' => '#,##0']],
            ['Steel utilisation', (float) ($totals['utilisation_pct'] ?? 0), ['numFmt' => '0.00"  %"']],
            ['Reusable offcut (mm)', (int) ($totals['reusable_offcut_mm'] ?? 0), ['numFmt' => '#,##0']],
            ['Scrap (mm)', (int) ($totals['scrap_mm'] ?? 0), ['numFmt' => '#,##0']],
            ['Nominal mass (kg)', (float) ($totals['weight_kg'] ?? 0), ['numFmt' => '#,##0.0']],
            ['Optimality', self::optimalityText($plan), []],
        ];

        $row = 4;
        foreach ($facts as [$name, $amount, $format]) {
            $sheet->cell($row, 1, $name, $label);
            $highlight = $name === 'Bars to buy';
            $sheet->cell($row, 2, $amount, $highlight ? $big : ($value + $format));
            $sheet->merge($row, 2, $row, $highlight ? 3 : 4);
            if ($highlight) {
                $sheet->height($row, 30);
            }
            $row++;
        }

        $row++;
        $sheet->cell($row, 1, 'By diameter', ['bold' => true, 'size' => 12, 'color' => Palette::INK]);
        $sheet->merge($row, 1, $row, 10);
        $row++;

        $header = [
            'Diameter', 'Grade', 'Bars', 'Pieces', 'Cut length (m)',
            'Utilisation', 'Lower bound', 'Reusable (m)', 'Scrap (m)', 'Optimality',
        ];
        $headerStyle = ['bold' => true, 'fill' => Palette::HEADER, 'border' => true, 'wrap' => true];
        foreach ($header as $index => $text) {
            $sheet->cell($row, $index + 1, $text, $headerStyle + ['align' => $index >= 2 ? 'right' : 'left']);
        }
        $sheet->height($row, 26);
        $headerRow = $row;
        $row++;

        foreach (self::groups($plan) as $group) {
            $style = ['border' => true];
            $sheet->cell($row, 1, 'Ø' . (int) ($group['diameter'] ?? 0), $style + ['bold' => true]);
            $sheet->cell($row, 2, (string) ($group['grade'] ?? ''), $style);
            $sheet->cell($row, 3, (int) ($group['bars_needed'] ?? 0), $style + ['align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell($row, 4, (int) ($group['pieces'] ?? 0), $style + ['align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell($row, 5, round(((int) ($group['useful_mm'] ?? 0)) / 1000, 2), $style + ['align' => 'right', 'numFmt' => '#,##0.00']);
            $sheet->cell($row, 6, (float) ($group['utilisation_pct'] ?? 0), $style + ['align' => 'right', 'numFmt' => '0.0"  %"']);
            $sheet->cell($row, 7, (int) ($group['lower_bound_bars'] ?? 0), $style + ['align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell($row, 8, round(((int) ($group['reusable_offcut_mm'] ?? 0)) / 1000, 2), $style + ['align' => 'right', 'numFmt' => '#,##0.00']);
            $sheet->cell($row, 9, round(((int) ($group['scrap_mm'] ?? 0)) / 1000, 2), $style + ['align' => 'right', 'numFmt' => '#,##0.00']);
            $sheet->cell($row, 10, (string) ($group['optimality'] ?? ''), $style);
            $row++;
        }

        $totalStyle = ['bold' => true, 'fill' => Palette::HEADER, 'border' => true];
        $sheet->cell($row, 1, 'Total', $totalStyle);
        $sheet->cell($row, 2, '', $totalStyle);
        $sheet->cell($row, 3, (int) ($totals['bars_needed'] ?? 0), $totalStyle + ['align' => 'right', 'numFmt' => '#,##0']);
        $sheet->cell($row, 4, (int) ($totals['pieces'] ?? 0), $totalStyle + ['align' => 'right', 'numFmt' => '#,##0']);
        $sheet->cell($row, 5, round(((int) ($totals['useful_mm'] ?? 0)) / 1000, 2), $totalStyle + ['align' => 'right', 'numFmt' => '#,##0.00']);
        $sheet->cell($row, 6, (float) ($totals['utilisation_pct'] ?? 0), $totalStyle + ['align' => 'right', 'numFmt' => '0.0"  %"']);
        $sheet->cell($row, 7, '', $totalStyle);
        $sheet->cell($row, 8, round(((int) ($totals['reusable_offcut_mm'] ?? 0)) / 1000, 2), $totalStyle + ['align' => 'right', 'numFmt' => '#,##0.00']);
        $sheet->cell($row, 9, round(((int) ($totals['scrap_mm'] ?? 0)) / 1000, 2), $totalStyle + ['align' => 'right', 'numFmt' => '#,##0.00']);
        $sheet->cell($row, 10, '', $totalStyle);
        $sheet->filter('A' . $headerRow . ':J' . ($row - 1));
        $row += 2;

        $row = self::wasteTable($sheet, $plan, $totals, $row);
        $row++;
        self::legendTable($sheet, $plan, $row);
    }

    /** @param array<string,mixed> $plan @param array<string,mixed> $totals */
    private static function wasteTable(Sheet $sheet, array $plan, array $totals, int $row): int
    {
        $sheet->cell($row, 1, 'Where the steel goes', ['bold' => true, 'size' => 12, 'color' => Palette::INK]);
        $sheet->merge($row, 1, $row, 10);
        $row++;

        $headerStyle = ['bold' => true, 'fill' => Palette::HEADER, 'border' => true];
        foreach (['Category', 'Millimetres', 'Share of the bars'] as $index => $text) {
            $sheet->cell($row, $index + 1, $text, $headerStyle + ['align' => $index === 0 ? 'left' : 'right']);
        }
        $row++;

        $stock = max(1, (int) ($totals['total_consumption_mm'] ?? 0));
        $rows = [
            ['Cut into pieces', (int) ($totals['useful_mm'] ?? 0)],
            ['Lost to saw kerf', (int) ($totals['kerf_loss_mm'] ?? 0)],
            ['Lost to end trim', (int) ($totals['trim_loss_mm'] ?? 0)],
            ['Reusable offcut', (int) ($totals['reusable_offcut_mm'] ?? 0)],
            ['Scrap', (int) ($totals['scrap_mm'] ?? 0)],
        ];

        $style = ['border' => true];
        foreach ($rows as [$name, $millimetres]) {
            $sheet->cell($row, 1, $name, $style);
            $sheet->cell($row, 2, $millimetres, $style + ['align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell($row, 3, $millimetres / $stock, $style + ['align' => 'right', 'numFmt' => '0.0"  %"']);
            $row++;
        }

        $sheet->cell($row, 1, 'Steel bought (bars × length)', $style + ['bold' => true]);
        $sheet->cell($row, 2, $stock, $style + ['bold' => true, 'align' => 'right', 'numFmt' => '#,##0']);
        $sheet->cell($row, 3, 1.0, $style + ['bold' => true, 'align' => 'right', 'numFmt' => '0.0"  %"']);
        $row++;

        $params = is_array($plan['params'] ?? null) ? $plan['params'] : [];
        $sheet->cell(
            $row,
            1,
            sprintf(
                'Rules: %d mm end trim per bar, %d mm saw kerf per cut, offcuts under %d mm counted as scrap.',
                (int) ($params['trim_mm'] ?? 0),
                (int) ($params['kerf_mm'] ?? 0),
                (int) ($params['min_reusable_offcut_mm'] ?? 0)
            ),
            ['color' => Palette::MUTED]
        );
        $sheet->merge($row, 1, $row, 10);

        return $row + 1;
    }

    /** @param array<string,mixed> $plan */
    private static function legendTable(Sheet $sheet, array $plan, int $row): int
    {
        $sheet->cell($row, 1, 'Colour key — every cut length in this plan', ['bold' => true, 'size' => 12, 'color' => Palette::INK]);
        $sheet->merge($row, 1, $row, 10);
        $row++;

        $headerStyle = ['bold' => true, 'fill' => Palette::HEADER, 'border' => true];
        $sheet->cell($row, 1, 'Colour', $headerStyle);
        $sheet->cell($row, 2, 'Cut length (mm)', $headerStyle);
        $sheet->cell($row, 3, 'Pieces', $headerStyle + ['align' => 'right']);
        $sheet->cell($row, 4, 'Diameters', $headerStyle);
        $row++;

        foreach (self::lengths($plan) as $length) {
            $sheet->cell($row, 1, '', ['fill' => $length['colour'], 'border' => true]);
            $sheet->cell($row, 2, $length['length'], ['border' => true, 'numFmt' => '#,##0']);
            $sheet->cell($row, 3, $length['pieces'], ['border' => true, 'align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell(
                $row,
                4,
                implode(', ', array_map(static fn (int $d): string => 'Ø' . $d, $length['diameters'])),
                ['border' => true]
            );
            $row++;
        }

        $row++;
        $sheet->cell($row, 1, 'Checked before it was stored', ['bold' => true, 'color' => Palette::MUTED]);
        $row++;
        $sheet->cell(
            $row,
            1,
            'Every bar was re-derived from its cut list: remainder = stock − trim − cuts − kerf, the pieces cover exactly what the '
            . 'schedule asked for, and the optimality label matches the certified lower bound. Total cuts: '
            . count(self::barsOf($plan)) . ' stock bars.'
        );
        $sheet->merge($row, 1, $row, 10)->height($row, 30);

        return $row;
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
        $widths = [1 => 6, 2 => 46, 3 => 6, 4 => 11, 5 => 11, 6 => 11];
        for ($cell = 0; $cell < self::STRIP_CELLS; $cell++) {
            $widths[7 + $cell] = 1.15;
        }
        $sheet->widths($widths);

        $sheet->cell(1, 1, sprintf('Cutting plan — %s mm stock bars', self::thousands($stock)), ['bold' => true, 'size' => 14, 'color' => Palette::BRAND]);
        $sheet->merge(1, 1, 1, $lastCol)->height(1, 24);

        $sheet->cell(
            2,
            1,
            'One row per stock bar. The strip reads left→right in the same order as the cuts: colours are the cut lengths (see the colour key on the Summary sheet), grey is end trim or kerf, pale green a reusable offcut, pale red scrap.',
            ['color' => Palette::MUTED]
        );
        $sheet->merge(2, 1, 2, $lastCol);

        $row = 4;
        foreach (self::groups($plan) as $group) {
            $diameter = (int) ($group['diameter'] ?? 0);
            $bars = self::bars($group);

            $sheet->cell(
                $row,
                1,
                sprintf(
                    'Ø%d · %s — %d bars · %s pieces · %.1f %% used · lower bound %d · %s',
                    $diameter,
                    (string) ($group['grade'] ?? 'grade not given'),
                    (int) ($group['bars_needed'] ?? 0),
                    self::thousands((int) ($group['pieces'] ?? 0)),
                    (float) ($group['utilisation_pct'] ?? 0),
                    (int) ($group['lower_bound_bars'] ?? 0),
                    (string) ($group['optimality'] ?? '')
                ),
                ['bold' => true, 'size' => 12, 'fill' => Palette::BRAND_SOFT, 'color' => Palette::BRAND_INK]
            );
            $sheet->merge($row, 1, $row, $lastCol)->height($row, 22);
            $row++;

            $headerStyle = ['bold' => true, 'fill' => Palette::HEADER, 'border' => true, 'wrap' => true, 'valign' => 'center'];
            $headers = ['Bar', 'Cuts (mm)', 'Pcs', 'Cut total (mm)', 'Remainder (mm)', 'Offcut'];
            foreach ($headers as $index => $text) {
                $sheet->cell($row, $index + 1, $text, $headerStyle + ['align' => $index >= 2 ? 'right' : 'left']);
            }
            $sheet->cell($row, 7, 'Bar layout (to scale)', $headerStyle);
            $sheet->merge($row, 7, $row, $lastCol);
            $sheet->height($row, 22);
            $row++;

            foreach ($bars as $index => $bar) {
                $pieces = array_map(static fn (mixed $piece): int => (int) $piece, $bar['pieces_mm'] ?? []);
                // Alternating tint every other bar: a 52-row cutting list is
                // easier to follow across from the numbers to the drawing.
                $style = $index % 2 === 1 ? ['border' => true, 'fill' => '#F7F8FC'] : ['border' => true];

                $sheet->cell($row, 1, $index + 1, $style + ['align' => 'right']);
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

                foreach (self::strip($bar, $stock, $trim, $kerf, $lengths) as $offset => $cell) {
                    $sheet->cell($row, 7 + $offset, '', ['fill' => $cell['colour']]);
                }
                $sheet->height($row, 16);
                $row++;
            }

            $sheet->cell($row, 1, 'Total', ['bold' => true, 'fill' => Palette::HEADER, 'border' => true]);
            $sheet->cell($row, 2, '', ['fill' => Palette::HEADER, 'border' => true]);
            $sheet->cell($row, 3, (int) ($group['pieces'] ?? 0), ['bold' => true, 'fill' => Palette::HEADER, 'border' => true, 'align' => 'right']);
            $sheet->cell($row, 4, (int) ($group['useful_mm'] ?? 0), ['bold' => true, 'fill' => Palette::HEADER, 'border' => true, 'align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell($row, 5, (int) ($group['reusable_offcut_mm'] ?? 0) + (int) ($group['scrap_mm'] ?? 0), ['bold' => true, 'fill' => Palette::HEADER, 'border' => true, 'align' => 'right', 'numFmt' => '#,##0']);
            $sheet->cell($row, 6, '', ['fill' => Palette::HEADER, 'border' => true]);
            $sheet->merge($row, 7, $row, $lastCol)->cell($row, 7, '', ['fill' => Palette::HEADER, 'border' => true]);
            $row += 2;
        }

        $sheet->freeze(2, 1);
    }

    /* ----------------------------------------------------------- offcuts --- */

    /** @param array<string,mixed> $plan */
    private static function offcutSheet(Xlsx $book, array $plan): void
    {
        $sheet = $book->sheet('Offcuts', ['rows' => 30, 'cols' => 6]);
        $sheet->widths([1 => 12, 2 => 16, 3 => 10, 4 => 14, 5 => 14, 6 => 18]);

        $sheet->cell(1, 1, 'Offcuts and scrap', ['bold' => true, 'size' => 14, 'color' => Palette::BRAND]);
        $sheet->merge(1, 1, 1, 6)->height(1, 24);
        $sheet->cell(2, 1, 'Remainders per stock bar. Keep the reusable ones — they are the cheapest steel on site.', ['color' => Palette::MUTED]);
        $sheet->merge(2, 1, 2, 6);

        $row = 4;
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

            $sheet->cell($row, 1, sprintf('Ø%d · %s', (int) ($group['diameter'] ?? 0), (string) ($group['grade'] ?? '')), ['bold' => true, 'size' => 12, 'fill' => Palette::BRAND_SOFT]);
            $sheet->merge($row, 1, $row, 6);
            $row++;

            $headerStyle = ['bold' => true, 'fill' => Palette::HEADER, 'border' => true];
            foreach (['Offcut (mm)', 'Bars', 'Total (m)', 'Class', 'Worth keeping'] as $index => $text) {
                $sheet->cell($row, $index + 1, $text, $headerStyle + ['align' => $index >= 1 && $index <= 2 ? 'right' : 'left']);
            }
            $row++;

            $reusableTotal = 0;
            $reusableBars = 0;
            $styles = ['border' => true];
            foreach ($remainders as $remainder) {
                $sheet->cell($row, 1, $remainder['length'], $styles + ['numFmt' => '#,##0']);
                $sheet->cell($row, 2, $remainder['count'], $styles + ['align' => 'right']);
                $sheet->cell($row, 3, round($remainder['length'] * $remainder['count'] / 1000, 2), $styles + ['align' => 'right', 'numFmt' => '#,##0.00']);
                $sheet->cell($row, 4, $remainder['reusable'] ? 'reusable' : 'scrap', $styles + ['color' => $remainder['reusable'] ? '#0B7D6E' : '#B03A3A']);
                $sheet->cell($row, 5, $remainder['reusable'] ? 'yes' : 'no', $styles);
                if ($remainder['reusable']) {
                    $reusableTotal += $remainder['length'] * $remainder['count'];
                    $reusableBars += $remainder['count'];
                }
                $row++;
            }

            $sheet->cell($row, 1, 'Reusable', ['bold' => true, 'fill' => Palette::HEADER, 'border' => true]);
            $sheet->cell($row, 2, $reusableBars, ['bold' => true, 'fill' => Palette::HEADER, 'border' => true, 'align' => 'right']);
            $sheet->cell($row, 3, round($reusableTotal / 1000, 2), ['bold' => true, 'fill' => Palette::HEADER, 'border' => true, 'align' => 'right', 'numFmt' => '#,##0.00']);
            $sheet->merge($row, 4, $row, 6)->cell($row, 4, 'metres back into stock', ['fill' => Palette::HEADER, 'border' => true]);
            $row += 2;
        }
    }

    /* ----------------------------------------------------------- helpers --- */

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
            return 'not stated';
        }
        $proven = !array_diff($labels, ['PROVEN_OPTIMAL']);
        return implode(' / ', array_map(static fn (mixed $label): string => (string) $label, $labels))
            . ($proven ? ' — every diameter at its certified lower bound' : '');
    }

    private static function when(string $iso): string
    {
        $timestamp = strtotime($iso);
        return $timestamp === false ? $iso : gmdate('Y-m-d H:i', $timestamp) . ' UTC';
    }

    private static function thousands(int $value): string
    {
        return (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ' ', (string) $value);
    }
}
