<?php

declare(strict_types=1);

namespace App\Job;

/**
 * Plain-text rendering of a finished run — what tools/pipeline.php prints and
 * what a support engineer pastes into an email.
 *
 * Kept out of the CLI script so the wording and the arithmetic of the table can
 * be tested without proc_open (the sandbox has no PHP process functions).
 */
final class PlanReport
{
    /**
     * @param array<string,mixed> $preview preview summary (rows, pieces, by_diameter)
     * @param array<string,mixed> $summary PlanSummary::toArray()
     */
    public static function render(array $preview, array $summary, string $fingerprint = ''): string
    {
        $lines = [];
        $lines[] = sprintf(
            'Read %d rows (%d flagged): %s pieces, %.2f m of bar',
            (int) ($preview['rows'] ?? 0),
            (int) ($preview['flagged_rows'] ?? 0),
            self::qty((int) ($preview['pieces'] ?? 0)),
            ((int) ($preview['total_length_mm'] ?? 0)) / 1000
        );

        foreach ($preview['by_diameter'] ?? [] as $group) {
            $lines[] = sprintf(
                '  Ø%-3s %-10s %5s pcs %9.2f m',
                (string) $group['diameter_mm'],
                $group['grade'] !== '' ? $group['grade'] : '—',
                self::qty((int) $group['pieces']),
                ((int) $group['total_length_mm']) / 1000
            );
        }

        $lines[] = '';
        $lines[] = (string) ($summary['answer'] ?? '');
        $lines[] = '';
        $lines[] = sprintf(
            '%-6s %-10s %5s %6s %8s %10s %10s  %s',
            'Dia', 'Grade', 'Bars', 'Pcs', 'Used', 'Offcut m', 'Scrap m', ''
        );

        foreach ($summary['groups'] ?? [] as $group) {
            $lines[] = sprintf(
                'Ø%-5s %-10s %5s %6s %7.1f%% %10.2f %10.2f  %s',
                (string) $group['diameter'],
                $group['grade'] !== '' ? $group['grade'] : '—',
                self::qty((int) $group['bars_needed']),
                self::qty((int) $group['pieces']),
                (float) $group['utilisation_pct'],
                ((int) $group['reusable_offcut_mm']) / 1000,
                ((int) $group['scrap_mm']) / 1000,
                (string) $group['optimality']
            );
        }

        $totals = $summary['totals'] ?? [];
        $lines[] = sprintf(
            '%-6s %-10s %5s %6s %7.1f%% %10.2f %10.2f',
            'Total', '',
            self::qty((int) ($totals['bars_needed'] ?? 0)),
            self::qty((int) ($totals['pieces'] ?? 0)),
            (float) ($totals['utilisation_pct'] ?? 0),
            ((int) ($totals['reusable_offcut_mm'] ?? 0)) / 1000,
            ((int) ($totals['scrap_mm'] ?? 0)) / 1000
        );

        $lines[] = '';
        // Two masses: what is cut and what is bought. The difference is the
        // offcut, already listed above — not waste that needs explaining twice.
        $lines[] = sprintf(
            'Nominal mass: %.1f kg cut out of %.1f kg bought',
            (float) ($totals['weight_kg'] ?? 0),
            (float) ($totals['stock_weight_kg'] ?? 0)
        );
        $lines[] = sprintf(
            'Verified: calculation checked · optimisation %s · engineering input your check',
            self::proven($summary) ? 'proven' : 'best found'
        );
        if ($fingerprint !== '') {
            $lines[] = 'Job fingerprint ' . substr($fingerprint, 0, 12) . '…';
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<string,mixed> $summary
     */
    private static function proven(array $summary): bool
    {
        $labels = [];
        foreach ((array) ($summary['groups'] ?? []) as $group) {
            if (is_array($group)) {
                $labels[] = (string) ($group['optimality'] ?? '');
            }
        }

        return $labels !== [] && !array_diff($labels, ['PROVEN_OPTIMAL']);
    }

    /** Thin thousands separator: 12000 → "12 000", so a column of numbers stays readable. */
    private static function qty(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }
}
