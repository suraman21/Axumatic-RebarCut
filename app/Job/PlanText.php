<?php

declare(strict_types=1);

namespace App\Job;

/**
 * How a plan says the things a schedule may not tell us.
 *
 * A BBS often has no grade column, or leaves it empty for some rows. The engine
 * still plans the demand — grouped by diameter — but a plan that quietly prints
 * an empty cell invites a fitter to mix two grades in one bundle. So the missing
 * value is *named* (`grade not given`), the plan says out loud that it is an
 * assumption, and every surface — screen, PDF, workbook — uses this one wording.
 *
 * Kept here rather than in each renderer because three renderers disagreeing is
 * how "B500BWR" became "grade not given" on one page and a blank cell on the
 * next.
 */
final class PlanText
{
    /** What the report prints where the schedule gave no grade. */
    public const GRADE_UNKNOWN = 'grade not given';

    /** Whitespace is not a grade. */
    public static function hasGrade(mixed $grade): bool
    {
        return trim((string) $grade) !== '';
    }

    public static function grade(mixed $grade): string
    {
        return self::hasGrade($grade) ? trim((string) $grade) : self::GRADE_UNKNOWN;
    }

    /**
     * Diameters whose demand has no grade at all — the ones the plan must warn
     * about before steel is ordered.
     *
     * @param array<string,mixed> $plan
     * @return list<int>
     */
    public static function ungradedDiameters(array $plan): array
    {
        $diameters = [];
        foreach (($plan['groups'] ?? []) as $group) {
            if (!is_array($group) || self::hasGrade($group['grade'] ?? '')) {
                continue;
            }
            $diameter = (int) ($group['diameter'] ?? 0);
            if (!in_array($diameter, $diameters, true)) {
                $diameters[] = $diameter;
            }
        }
        sort($diameters);

        return $diameters;
    }

    /**
     * The sentence a plan carries when at least one diameter has no grade, or an
     * empty string when every group names one. Written once so the screen, the
     * PDF and the workbook cannot drift apart.
     *
     * @param array<string,mixed> $plan
     */
    public static function gradeNote(array $plan): string
    {
        $diameters = self::ungradedDiameters($plan);
        if ($diameters === []) {
            return '';
        }

        $names = array_map(static fn (int $diameter): string => 'Ø' . $diameter, $diameters);

        return sprintf(
            'No grade is given for %s — each is planned as one group by diameter only. '
            . 'Confirm the grade before ordering: two grades of the same diameter must not be mixed in one plan.',
            self::joinWords($names)
        );
    }

    /**
     * The sentence a plan carries when it was built from part of a workbook, or
     * an empty string when the whole schedule was read.
     *
     * A block that could not be read is left out only because the operator said
     * so; "proven optimal" is still true for the pieces in the plan. What must
     * never happen is a reader of the PDF believing the whole schedule is here.
     *
     * @param array<string,mixed> $plan
     */
    public static function coverageNote(array $plan): string
    {
        $coverage = is_array($plan['coverage'] ?? null) ? $plan['coverage'] : [];
        $unread = (int) ($coverage['blocks_unread'] ?? 0);
        if ($unread <= 0) {
            return self::totalsNote($plan);
        }
        $pieces = (int) ($coverage['pieces'] ?? 0);
        $flagged = (int) ($coverage['flagged_rows'] ?? 0);

        return sprintf(
            'Partial schedule: %s of this workbook could not be read, so the plan covers %s '
            . 'from %s. Optimality applies to those pieces only — map the block by hand and '
            . 'plan again before ordering steel against the whole schedule.',
            $unread === 1 ? 'one block' : (string) $unread . ' blocks',
            $pieces === 1 ? '1 piece' : number_format($pieces) . ' pieces',
            $flagged > 0
                ? number_format($flagged) . ' row' . ($flagged === 1 ? '' : 's') . ' that could be read'
                : 'the rows that could be read'
        );
    }

    /**
     * The sheet's own total, when the rows did not add up to it.
     *
     * A plan printed on paper carries this or it carries nothing: the sheet says
     * 104 pieces, the plan holds 28, and the fitter has to know before the steel
     * is cut — not because the optimiser was wrong, but because the import was
     * short of the schedule.
     */
    public static function totalsNote(array $plan): string
    {
        $coverage = is_array($plan['coverage'] ?? null) ? $plan['coverage'] : [];
        if (($coverage['totals_agree'] ?? null) !== false) {
            return '';
        }
        $claim = is_array($coverage['totals_expected'] ?? null) ? $coverage['totals_expected'] : [];
        $claimed = (float) ($claim['value'] ?? 0);
        $read = (float) ($claim['read'] ?? 0);
        if ($claimed <= 0) {
            return 'Partial schedule: the sheet\'s own totals do not match the rows that were read. '
                . 'Check the workbook before ordering steel against this plan.';
        }

        return sprintf(
            'Partial schedule: the sheet says %s, and %s could be read from it. '
            . 'Optimality applies to the pieces in this plan only — check the workbook before '
            . 'ordering steel against the whole schedule.',
            self::count($claimed),
            self::count($read)
        );
    }

    private static function count(float $value): string
    {
        $rounded = (int) round($value);
        $noun = $rounded === 1 ? 'piece' : 'pieces';

        return number_format($rounded) . ' ' . $noun;
    }

    /**
     * "a", "a and b", "a, b and c" — a list a person reads aloud.
     *
     * @param list<string> $words
     */
    private static function joinWords(array $words): string
    {
        $count = count($words);
        if ($count <= 1) {
            return (string) ($words[0] ?? '');
        }
        $last = array_pop($words);

        return implode(', ', $words) . ' and ' . $last;
    }
}
