<?php

declare(strict_types=1);

namespace App\Job;

/**
 * The answer to the question the customer asks: *for this schedule and this
 * stock length, how many bars do I buy?*
 *
 * Built only from a result ResultValidator has already checked bar by bar, so
 * the numbers here are derived twice (engine + independent recomputation) and
 * the totals always balance: useful + kerf + trim + reusable + scrap == bars × stock.
 *
 * Weight uses the conventional nominal mass d²/162 kg per metre. It is a
 * commercial estimate for ordering, not a certified mass.
 */
final class PlanSummary
{
    /**
     * @param list<array<string,mixed>> $groups
     * @param array<string,mixed> $totals
     */
    private function __construct(
        public readonly int $stockLenMm,
        public readonly array $groups,
        public readonly array $totals,
    ) {
    }

    /**
     * @param list<array<string,mixed>> $groups
     * @param array<string,mixed> $totals
     */
    public static function from(int $stockLenMm, array $groups, array $totals): self
    {
        return new self($stockLenMm, array_values($groups), $totals);
    }

    /** Bars to buy at the chosen stock length — the headline number. */
    public function barsNeeded(): int
    {
        return (int) $this->totals['bars_needed'];
    }

    /** Bars per diameter, longest-first ordering of the schedule. */
    public function barsByDiameter(): array
    {
        $by = [];
        foreach ($this->groups as $group) {
            $by[] = ['diameter_mm' => $group['diameter'], 'bars' => $group['bars_needed']];
        }
        return $by;
    }

    /**
     * One line an engineer can read out loud.
     *
     *   "104 pieces → 22 bars of 12 000 mm (Ø12: 8, Ø16: 14) · 98.7 % used"
     */
    public function answer(): string
    {
        $perDiameter = [];
        foreach ($this->groups as $group) {
            $perDiameter[] = sprintf('Ø%d: %d', $group['diameter'], $group['bars_needed']);
        }
        return sprintf(
            '%s pieces → %s bars of %s mm (%s) · %.1f %% used',
            JobRequest::format((int) $this->totals['pieces']),
            JobRequest::format($this->barsNeeded()),
            JobRequest::format($this->stockLenMm),
            implode(', ', $perDiameter),
            (float) $this->totals['utilisation_pct']
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'stock_len_mm' => $this->stockLenMm,
            'bars_needed' => $this->barsNeeded(),
            'answer' => $this->answer(),
            'groups' => $this->groups,
            'totals' => $this->totals,
            'purchase' => [
                ['stock_len_mm' => $this->stockLenMm, 'bars' => $this->barsNeeded()],
            ],
        ];
    }

    /** Nominal mass in kg for a length of bar: d²/162 kg per metre. */
    public static function weightKg(int $diameterMm, int $lengthMm): float
    {
        if ($diameterMm <= 0 || $lengthMm <= 0) {
            return 0.0;
        }
        return ($diameterMm * $diameterMm / 162.0) * ($lengthMm / 1000.0);
    }
}
