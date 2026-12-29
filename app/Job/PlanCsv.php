<?php

declare(strict_types=1);

namespace App\Job;

/**
 * The stored plan as a spreadsheet-friendly CSV.
 *
 * Why CSV and not .xlsx: a plan is a plain table, Excel opens CSV without a
 * library, and the shop's machine or phone can read it. Server-side .xlsx/PDF
 * rendering needs PhpSpreadsheet/Dompdf (P3-03, P3-04) and neither is installed.
 *
 * The output is deliberately boring and testable: CRLF line endings, a UTF-8
 * BOM so Excel shows "Ø" correctly, one row per stock bar, and a guard against
 * CSV formula injection (a cell starting with = + - @ gets an apostrophe).
 */
final class PlanCsv
{
    private const BOM = "\xEF\xBB\xBF";

    /**
     * @param array<string,mixed> $plan the `plan` object from SchedulesApi::plan()
     */
    public static function render(array $plan): string
    {
        $totals = is_array($plan['totals'] ?? null) ? $plan['totals'] : [];
        $groups = is_array($plan['groups'] ?? null) ? $plan['groups'] : [];

        $lines = [];

        $lines[] = self::row(['Axumatic RebarCut — cutting plan']);
        $lines[] = self::row(['Schedule', (string) ($plan['filename'] ?? '')]);
        $lines[] = self::row(['Planned', (string) ($plan['created_at'] ?? '')]);
        $lines[] = self::row(['Plan id', (string) ($plan['id'] ?? '')]);
        $lines[] = self::row(['Stock bar length (mm)', (string) (int) ($plan['stock_len_mm'] ?? 0)]);
        $lines[] = self::row(['Stock bars required', (string) (int) ($totals['bars_needed'] ?? 0)]);
        $lines[] = self::row(['Pieces', (string) (int) ($totals['pieces'] ?? 0)]);
        $lines[] = self::row(['Steel utilisation (%)', self::number($totals['utilisation_pct'] ?? 0)]);
        $lines[] = self::row(['Reusable offcut (mm)', (string) (int) ($totals['reusable_offcut_mm'] ?? 0)]);
        $lines[] = self::row(['Scrap (mm)', (string) (int) ($totals['scrap_mm'] ?? 0)]);
        $lines[] = self::row(['Optimality', implode(' / ', is_array($plan['optimality'] ?? null) ? $plan['optimality'] : [])]);
        $coverage = PlanText::coverageNote($plan);
        if ($coverage !== '') {
            $lines[] = self::row(['Coverage', $coverage]);
        }
        $lines[] = '';
        $lines[] = self::row([
            'Diameter (mm)',
            'Grade',
            'Bar',
            'Cuts (mm)',
            'Pieces',
            'Bar total (mm)',
            'Remainder (mm)',
            'Offcut',
        ]);

        foreach ($groups as $group) {
            $diameter = (int) ($group['diameter'] ?? 0);
            // A blank grade cell in a spreadsheet reads as "same as above".
            $grade = PlanText::grade($group['grade'] ?? '');
            $bars = is_array($group['bars'] ?? null) ? $group['bars'] : [];

            foreach ($bars as $index => $bar) {
                $pieces = is_array($bar['pieces_mm'] ?? null) ? $bar['pieces_mm'] : [];
                $total = 0;
                foreach ($pieces as $piece) {
                    $total += (int) $piece;
                }
                $lines[] = self::row([
                    (string) $diameter,
                    $grade,
                    (string) ((int) $index + 1),
                    implode(' + ', array_map(static fn ($piece): string => (string) (int) $piece, $pieces)),
                    (string) count($pieces),
                    (string) $total,
                    (string) (int) ($bar['remainder_mm'] ?? 0),
                    !empty($bar['reusable']) ? 'reusable' : 'scrap',
                ]);
            }
        }

        return self::BOM . implode("\r\n", $lines) . "\r\n";
    }

    /**
     * One CSV line: quoted only when needed, and never a live formula.
     *
     * @param list<string> $cells
     */
    private static function row(array $cells): string
    {
        return implode(',', array_map(self::cell(...), $cells));
    }

    private static function cell(string $value): string
    {
        // CSV injection: Excel treats a leading =, +, - or @ as a formula. The
        // only free-text columns are the grade and the schedule name, but the
        // rule applies to every cell so a hostile filename cannot execute.
        if ($value !== '' && strpbrk($value[0], "=+-@\t\r") !== false) {
            $value = "'" . $value;
        }

        if (strpbrk($value, ",\"\r\n") === false) {
            return $value;
        }

        return '"' . str_replace('"', '""', $value) . '"';
    }

    private static function number(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
