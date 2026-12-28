<?php

declare(strict_types=1);

namespace App\Job;

use App\Import\ImportException;

/**
 * Re-derives the whole cutting plan from the engine's own bar list.
 *
 * The engine is a child process reading a file we wrote; its output is untrusted
 * like any other input. Rather than spot-checking a few fields, this class
 * rebuilds every group total from `bars[].pieces_mm` and refuses the result
 * unless it matches what the engine claims, the waste budget balances to the
 * millimetre, and every demanded length was actually cut. A subtly wrong plan
 * (one bar short, a lost 3 000 mm piece) is worse than an error page: somebody
 * would cut steel to it.
 *
 * Rejections are E3004 — a server-side failure with no user action, because a
 * disagreement here means a bug, not a bad spreadsheet.
 */
final class ResultValidator
{
    private const OPTIMALITY = ['PROVEN_OPTIMAL', 'BEST_FOUND', 'FEASIBLE'];
    private const PCT_TOLERANCE = 0.02;

    /**
     * @param array<string,mixed> $job the job document sent to the solver
     * @param array<string,mixed> $payload decoded engine stdout
     *
     * @throws ImportException
     */
    public function validate(array $job, array $payload): PlanSummary
    {
        if (($payload['ok'] ?? false) !== true) {
            throw new ImportException('E3004', self::engineError($payload));
        }
        $result = $payload['result'] ?? null;
        if (!is_array($result)) {
            throw new ImportException('E3004', 'the engine returned no result object');
        }

        $stock = self::int($job['stock_len_mm'] ?? null, 'stock_len_mm');
        $kerf = self::int($job['kerf_mm'] ?? 0, 'kerf_mm');
        $trim = self::int($job['trim_mm'] ?? 0, 'trim_mm');
        $minReusable = self::int($job['min_reusable_offcut_mm'] ?? 0, 'min_reusable_offcut_mm');

        $jobGroups = $job['groups'] ?? [];
        $engineGroups = $result['groups'] ?? [];
        if (!is_array($jobGroups) || !is_array($engineGroups)) {
            throw new ImportException('E3004', 'job or result groups are not a list');
        }
        if (count($jobGroups) !== count($engineGroups)) {
            throw new ImportException('E3004', sprintf(
                'the engine returned %d groups for a %d-group job',
                count($engineGroups),
                count($jobGroups)
            ));
        }

        $byKey = [];
        foreach ($engineGroups as $group) {
            if (!is_array($group)) {
                throw new ImportException('E3004', 'a result group is not an object');
            }
            $key = self::int($group['diameter'] ?? null, 'diameter') . '|' . (string) ($group['grade'] ?? '');
            if (isset($byKey[$key])) {
                throw new ImportException('E3004', 'the same diameter/grade appears twice in the result');
            }
            $byKey[$key] = $group;
        }

        $summaries = [];
        $totals = [
            'bars_needed' => 0,
            'pieces' => 0,
            'useful_mm' => 0,
            'kerf_loss_mm' => 0,
            'trim_loss_mm' => 0,
            'reusable_offcut_mm' => 0,
            'reusable_offcuts' => 0,
            'scrap_mm' => 0,
            'total_consumption_mm' => 0,
            'weight_kg' => 0.0,
            'stock_weight_kg' => 0.0,
        ];

        foreach (array_values($jobGroups) as $jobGroup) {
            if (!is_array($jobGroup)) {
                throw new ImportException('E3004', 'a job group is not an object');
            }
            $diameter = self::int($jobGroup['diameter'] ?? null, 'diameter');
            $grade = (string) ($jobGroup['grade'] ?? '');
            $key = $diameter . '|' . $grade;
            if (!isset($byKey[$key])) {
                throw new ImportException('E3004', sprintf('no result group for Ø%d %s', $diameter, $grade));
            }

            $summary = $this->validateGroup(
                $diameter,
                $grade,
                $jobGroup,
                $byKey[$key],
                $stock,
                $kerf,
                $trim,
                $minReusable,
            );
            $summaries[] = $summary;

            foreach (['bars_needed', 'pieces', 'useful_mm', 'kerf_loss_mm', 'trim_loss_mm', 'reusable_offcut_mm', 'reusable_offcuts', 'scrap_mm', 'total_consumption_mm'] as $field) {
                $totals[$field] += (int) $summary[$field];
            }
            $totals['weight_kg'] += (float) $summary['weight_kg'];
            $totals['stock_weight_kg'] += (float) $summary['stock_weight_kg'];
        }

        if ($totals['total_consumption_mm'] !== $totals['bars_needed'] * $stock) {
            throw new ImportException('E3004', 'bars × stock does not equal total consumption');
        }

        $totals['utilisation_pct'] = $totals['total_consumption_mm'] > 0
            ? round($totals['useful_mm'] / $totals['total_consumption_mm'] * 100, 2)
            : 0.0;
        $totals['waste_pct'] = $totals['total_consumption_mm'] > 0
            ? round(
                ($totals['scrap_mm'] + $totals['kerf_loss_mm'] + $totals['trim_loss_mm'])
                / $totals['total_consumption_mm'] * 100,
                2
            )
            : 0.0;
        $totals['weight_kg'] = round($totals['weight_kg'], 1);
        $totals['stock_weight_kg'] = round($totals['stock_weight_kg'], 1);

        $this->assertEngineTotals($result['totals'] ?? null, $totals);

        return PlanSummary::from($stock, $summaries, $totals);
    }

    /**
     * @param array<string,mixed> $jobGroup
     * @param array<string,mixed> $engineGroup
     * @return array<string,mixed>
     */
    private function validateGroup(
        int $diameter,
        string $grade,
        array $jobGroup,
        array $engineGroup,
        int $stock,
        int $kerf,
        int $trim,
        int $minReusable,
    ): array {
        if ((int) ($engineGroup['diameter'] ?? 0) !== $diameter) {
            throw new ImportException('E3004', 'group diameter does not match the job');
        }
        if ((string) ($engineGroup['grade'] ?? '') !== $grade) {
            throw new ImportException('E3004', 'group grade does not match the job');
        }
        if (($engineGroup['error'] ?? null) !== null) {
            throw new ImportException('E3004', 'engine reported a group error: ' . (string) $engineGroup['error']);
        }

        $bars = $engineGroup['bars'] ?? null;
        if (!is_array($bars) || $bars === []) {
            throw new ImportException('E3004', 'a group has no bars');
        }
        $barsUsed = self::int($engineGroup['bars_used'] ?? null, 'bars_used');
        if (count($bars) !== $barsUsed) {
            throw new ImportException('E3004', 'bars_used does not match the number of bars returned');
        }

        $usable = $stock - $trim;
        $useful = 0;
        $kerfLoss = 0;
        $trimLoss = 0;
        $reusable = 0;
        $reusableCount = 0;
        $scrap = 0;
        $pieces = 0;
        $cut = []; // length => count, rebuilt from the bar list

        foreach ($bars as $index => $bar) {
            if (!is_array($bar)) {
                throw new ImportException('E3004', 'a bar is not an object');
            }
            $barPieces = $bar['pieces_mm'] ?? null;
            if (!is_array($barPieces) || $barPieces === []) {
                throw new ImportException('E3004', sprintf('bar %d has no pieces', $index + 1));
            }

            $barSum = 0;
            foreach ($barPieces as $piece) {
                if (!is_int($piece) || $piece <= 0) {
                    throw new ImportException('E3004', 'a cut length is not a positive integer');
                }
                $barSum += $piece;
                $cut[$piece] = ($cut[$piece] ?? 0) + 1;
            }
            $count = count($barPieces);

            $expectedRemainder = $usable - $barSum - $kerf * $count;
            if ($expectedRemainder < 0) {
                throw new ImportException('E3004', sprintf('bar %d over-fills its stock bar', $index + 1));
            }
            if (self::int($bar['remainder_mm'] ?? null, 'remainder_mm') !== $expectedRemainder) {
                throw new ImportException('E3004', sprintf('bar %d remainder does not add up', $index + 1));
            }
            $expectedReusable = $expectedRemainder >= $minReusable && $expectedRemainder > 0;
            if (($bar['reusable'] ?? null) !== $expectedReusable) {
                throw new ImportException('E3004', sprintf('bar %d offcut classification is wrong', $index + 1));
            }

            $pieces += $count;
            $useful += $barSum;
            $kerfLoss += $kerf * $count;
            $trimLoss += $trim;
            if ($expectedReusable) {
                $reusable += $expectedRemainder;
                $reusableCount++;
            } else {
                $scrap += $expectedRemainder;
            }
        }

        // Waste budget must balance to the millimetre.
        if ($useful + $kerfLoss + $trimLoss + $reusable + $scrap !== $barsUsed * $stock) {
            throw new ImportException('E3004', 'waste accounting does not balance (Ø' . $diameter . ')');
        }

        self::assertEquals($engineGroup, 'bars_used', $barsUsed);
        self::assertEquals($engineGroup, 'total_pieces', $pieces);
        self::assertEquals($engineGroup, 'useful_mm', $useful);
        self::assertEquals($engineGroup, 'kerf_loss_mm', $kerfLoss);
        self::assertEquals($engineGroup, 'trim_loss_mm', $trimLoss);
        self::assertEquals($engineGroup, 'reusable_offcut_mm', $reusable);
        self::assertEquals($engineGroup, 'scrap_mm', $scrap);
        self::assertEquals($engineGroup, 'total_consumption_mm', $barsUsed * $stock);

        $utilisation = $barsUsed * $stock > 0 ? $useful / ($barsUsed * $stock) * 100 : 0.0;
        self::assertClose($engineGroup, 'utilisation_pct', $utilisation);
        self::assertClose(
            $engineGroup,
            'waste_pct',
            $barsUsed * $stock > 0 ? ($scrap + $kerfLoss + $trimLoss) / ($barsUsed * $stock) * 100 : 0.0
        );

        // Every demanded length, and only demanded lengths, must be cut.
        $demand = [];
        $lengths = is_array($jobGroup['lengths'] ?? null) ? $jobGroup['lengths'] : [];
        $quantities = is_array($jobGroup['quantities'] ?? null) ? $jobGroup['quantities'] : [];
        if (count($lengths) !== count($quantities)) {
            throw new ImportException('E3004', 'job group lengths/quantities are mismatched');
        }
        foreach ($lengths as $i => $length) {
            $demand[(int) $length] = ($demand[(int) $length] ?? 0) + (int) $quantities[$i];
        }
        ksort($demand);
        ksort($cut);
        if ($demand !== $cut) {
            throw new ImportException('E3004', sprintf(
                'Ø%d cuts do not match demand (%d demanded pieces, %d cut)',
                $diameter,
                array_sum($demand),
                array_sum($cut)
            ));
        }

        $optimality = (string) ($engineGroup['optimality'] ?? '');
        if (!in_array($optimality, self::OPTIMALITY, true)) {
            throw new ImportException('E3004', 'unknown optimality label "' . $optimality . '"');
        }
        $lowerBound = self::int($engineGroup['lower_bound_bars'] ?? null, 'lower_bound_bars');
        if ($lowerBound < 1 || $barsUsed < $lowerBound) {
            throw new ImportException('E3004', 'bars_used is below the volume lower bound');
        }
        if ($optimality === 'PROVEN_OPTIMAL' && $barsUsed !== $lowerBound) {
            throw new ImportException('E3004', 'PROVEN_OPTIMAL but bars_used != lower bound');
        }

        return [
            'diameter' => $diameter,
            'grade' => $grade,
            'bars_needed' => $barsUsed,
            'pieces' => $pieces,
            'total_length_mm' => $useful,
            'bars' => $bars,
            'useful_mm' => $useful,
            'kerf_loss_mm' => $kerfLoss,
            'trim_loss_mm' => $trimLoss,
            'reusable_offcut_mm' => $reusable,
            'reusable_offcuts' => $reusableCount,
            'scrap_mm' => $scrap,
            'total_consumption_mm' => $barsUsed * $stock,
            'utilisation_pct' => round($utilisation, 2),
            'waste_pct' => round($barsUsed * $stock > 0 ? ($scrap + $kerfLoss + $trimLoss) / ($barsUsed * $stock) * 100 : 0.0, 2),
            'lower_bound_bars' => $lowerBound,
            'optimality' => $optimality,
            'gap_pct' => $barsUsed > 0 ? round(($barsUsed - $lowerBound) / $barsUsed * 100, 2) : 0.0,
            'weight_kg' => round(PlanSummary::weightKg($diameter, $useful), 1),
            'stock_weight_kg' => round(PlanSummary::weightKg($diameter, $barsUsed * $stock), 1),
        ];
    }

    /**
     * @param mixed $engineTotals
     * @param array<string,mixed> $totals
     */
    private function assertEngineTotals($engineTotals, array $totals): void
    {
        if (!is_array($engineTotals)) {
            throw new ImportException('E3004', 'the result has no totals object');
        }
        foreach (['bars_used' => 'bars_needed', 'useful_mm' => 'useful_mm', 'kerf_loss_mm' => 'kerf_loss_mm', 'trim_loss_mm' => 'trim_loss_mm', 'reusable_offcut_mm' => 'reusable_offcut_mm', 'scrap_mm' => 'scrap_mm', 'total_consumption_mm' => 'total_consumption_mm'] as $engineKey => $localKey) {
            if ((int) ($engineTotals[$engineKey] ?? -1) !== (int) $totals[$localKey]) {
                throw new ImportException('E3004', sprintf('result totals disagree on %s', $engineKey));
            }
        }
        if (self::asFloat($engineTotals['utilisation_pct'] ?? null) === null) {
            throw new ImportException('E3004', 'result totals have no utilisation');
        }
        $expected = (float) $totals['utilisation_pct'];
        if (abs((float) $engineTotals['utilisation_pct'] - $expected) > self::PCT_TOLERANCE) {
            throw new ImportException('E3004', 'result totals disagree on utilisation');
        }
    }

    /** @param array<string,mixed> $group */
    private static function assertEquals(array $group, string $key, int $expected): void
    {
        $actual = self::asInt($group[$key] ?? null);
        if ($actual === null || $actual !== $expected) {
            throw new ImportException('E3004', sprintf('group field %s is %s, recomputed %d', $key, var_export($actual, true), $expected));
        }
    }

    /** @param array<string,mixed> $group */
    private static function assertClose(array $group, string $key, float $expected): void
    {
        $actual = self::asFloat($group[$key] ?? null);
        if ($actual === null || abs($actual - $expected) > self::PCT_TOLERANCE) {
            throw new ImportException('E3004', sprintf('group field %s is %s, recomputed %.2f', $key, var_export($actual, true), $expected));
        }
    }

    private static function int(mixed $value, string $name): int
    {
        if (!is_int($value)) {
            throw new ImportException('E3004', sprintf('%s is not an integer', $name));
        }
        return $value;
    }

    private static function asInt(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    private static function asFloat(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        return null;
    }

    /** @param array<string,mixed> $payload */
    private static function engineError(array $payload): string
    {
        $error = $payload['error'] ?? null;
        if (is_string($error) && $error !== '') {
            return 'engine refused the job: ' . substr($error, 0, 300);
        }
        return 'the engine reported failure without a reason';
    }
}
