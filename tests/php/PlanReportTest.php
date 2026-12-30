<?php

declare(strict_types=1);

use App\Import\RowValidator;
use App\Job\PlanReport;
use App\Job\ResultValidator;
use Tests\Assert;

require_once __DIR__ . '/Support/Fakes.php';

use function Tests\Support\fixture;

return [
    'the text report answers "how many bars" with the real numbers' => static function (): void {
        $preview = (new RowValidator())->review(fixture('parsed.json'));
        $summary = (new ResultValidator())->validate(fixture('job-12m.json'), fixture('engine-12m.json'))->toArray();

        $report = PlanReport::render($preview->summary(), $summary, 'abcdef0123456789');

        Assert::contains('Read 8 rows (0 flagged): 104 pieces, 261.18 m of bar', $report);
        Assert::contains('Ø12  B500BWR       76 pcs    185.80 m', $report);
        Assert::contains('Ø16  B500BWR       28 pcs     75.38 m', $report);
        Assert::contains('104 pieces → 23 bars of 12 000 mm (Ø12: 16, Ø16: 7) · 94.6 % used', $report);
        Assert::contains('Ø12    B500BWR       16     76    96.8%', $report);
        Assert::contains('Ø16    B500BWR        7     28    89.7%', $report);
        Assert::contains('PROVEN_OPTIMAL', $report);
        Assert::contains('Total                23    104    94.6%      10.90       2.94', $report);
        Assert::contains('Nominal mass: 284.3 kg cut out of 303.4 kg bought', $report);
        Assert::contains('Verified: calculation checked · optimisation proven · engineering input your check', $report);
        Assert::contains('Job fingerprint abcdef012345…', $report);
    },

    'the report survives an empty-ish payload without warnings' => static function (): void {
        $report = PlanReport::render([], ['answer' => 'nothing', 'groups' => [], 'totals' => []]);
        Assert::contains('Read 0 rows (0 flagged): 0 pieces, 0.00 m of bar', $report);
        Assert::contains('nothing', $report);
        Assert::contains('Nominal mass: 0.0 kg cut out of 0.0 kg bought', $report);
        // No groups means no proof: the report must not claim optimality.
        Assert::contains('optimisation best found', $report);
    },
];
