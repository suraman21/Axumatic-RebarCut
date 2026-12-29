<?php

declare(strict_types=1);

use App\Job\PlanText;
use Tests\Assert;

/**
 * The words a plan uses for a value its source did not give it.
 *
 * A BBS with no grade column is common, and the engine plans it happily
 * (grouped by diameter). What must not happen is a plan that prints a *blank*
 * where a grade belongs — a fitter reads a blank as "same as the row above".
 */
return [
    'a blank or whitespace grade is named, not left empty' => static function (): void {
        Assert::same('grade not given', PlanText::grade(''));
        Assert::same('grade not given', PlanText::grade('   '));
        Assert::same('grade not given', PlanText::grade(null));
        Assert::same('B500BWR', PlanText::grade('B500BWR'));
        Assert::same('B500BWR', PlanText::grade("  B500BWR\n"));
    },

    'hasGrade treats whitespace as no grade' => static function (): void {
        Assert::false(PlanText::hasGrade(''));
        Assert::false(PlanText::hasGrade(" \t"));
        Assert::true(PlanText::hasGrade('Grade 60'));
    },

    'the diameters that need a warning are listed once, in order' => static function (): void {
        $plan = ['groups' => [
            ['diameter' => 16, 'grade' => ''],
            ['diameter' => 12, 'grade' => '  '],
            ['diameter' => 12, 'grade' => 'B500BWR'],
            ['diameter' => 20, 'grade' => 'B500BWR'],
        ]];

        Assert::same([12, 16], PlanText::ungradedDiameters($plan));
        Assert::same([], PlanText::ungradedDiameters(['groups' => [['diameter' => 12, 'grade' => 'B500BWR']]]));
        Assert::same([], PlanText::ungradedDiameters([]));
    },

    'the warning names the diameters and says why it matters' => static function (): void {
        $plan = ['groups' => [
            ['diameter' => 12, 'grade' => ''],
            ['diameter' => 16, 'grade' => ''],
        ]];

        $note = PlanText::gradeNote($plan);
        Assert::contains('No grade is given for Ø12 and Ø16', $note);
        Assert::contains('planned as one group by diameter only', $note);
        Assert::contains('must not be mixed', $note);

        // Three diameters read as a list, not as "Ø12, Ø16, Ø20".
        $three = PlanText::gradeNote(['groups' => [
            ['diameter' => 10, 'grade' => ''],
            ['diameter' => 12, 'grade' => ''],
            ['diameter' => 16, 'grade' => ''],
        ]]);
        Assert::contains('Ø10, Ø12 and Ø16', $three);

        // One present grade is enough to stay silent.
        Assert::same('', PlanText::gradeNote(['groups' => [['diameter' => 12, 'grade' => 'B500BWR']]]));
    },
];
