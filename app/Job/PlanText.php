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
