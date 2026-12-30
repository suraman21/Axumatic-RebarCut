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

    'a plan over part of a workbook says so, in one sentence, everywhere' => static function (): void {
        // Nothing to say about a complete schedule.
        Assert::same('', PlanText::coverageNote(['coverage' => ['blocks_unread' => 0, 'pieces' => 104]]));
        Assert::same('', PlanText::coverageNote([]));

        $partial = PlanText::coverageNote(['coverage' => [
            'blocks_unread' => 1,
            'pieces' => 28,
            'rows' => 2,
            'flagged_rows' => 0,
            'tables' => 1,
        ]]);

        // It names what was left out, what was planned, and what "optimal" means
        // here — the sentence the PDF, the workbook and the CSV all print.
        Assert::contains('Partial schedule', $partial);
        Assert::contains('one block', $partial);
        Assert::contains('28 pieces', $partial);
        Assert::contains('Optimality applies to those pieces only', $partial);

        // The second half of the same promise, for a file whose totals did not
        // add up: the sheet's number and the number that was read.
        $short = PlanText::coverageNote(['coverage' => [
            'blocks_unread' => 0,
            'pieces' => 28,
            'totals_agree' => false,
            'totals_expected' => ['label' => 'GRAND TOTAL', 'value' => 104.0, 'read' => 28.0, 'source_row' => 18],
        ]]);
        Assert::contains('Partial schedule', $short);
        Assert::contains('the sheet says 104 pieces', $short);
        Assert::contains('28 pieces could be read', $short);
        Assert::contains('before ordering steel', $short);

        // Nothing to check, or everything checks: no sentence at all. A sheet that
        // printed no totals must not read as a sheet that failed them.
        Assert::same('', PlanText::coverageNote(['coverage' => ['blocks_unread' => 0, 'totals_agree' => true]]));
        Assert::same('', PlanText::coverageNote(['coverage' => ['blocks_unread' => 0, 'totals_agree' => null]]));

        $two = PlanText::coverageNote(['coverage' => ['blocks_unread' => 2, 'pieces' => 1, 'flagged_rows' => 0]]);
        Assert::contains('2 blocks', $two);
        Assert::contains('1 piece', $two);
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
