<?php

declare(strict_types=1);

use App\Import\ImportException;
use App\Job\ResultValidator;
use Tests\Assert;

require_once __DIR__ . '/Support/Fakes.php';

use function Tests\Support\fixture;

/** The real 12 m plan for the user's footing schedule. */
function real_plan(): array
{
    return fixture('engine-12m.json');
}

/** @param array<string,mixed> $plan */
function tampered(callable $mutate): array
{
    $plan = real_plan();
    $mutate($plan['result']);
    return $plan;
}

return [
    'the recorded 12 m plan validates and answers the bar-count question' => static function (): void {
        $summary = (new ResultValidator())->validate(fixture('job-12m.json'), real_plan());

        Assert::same(12000, $summary->stockLenMm);
        Assert::same(23, $summary->barsNeeded(), 'Ø12: 16 bars + Ø16: 7 bars');
        Assert::same(
            [['diameter_mm' => 12, 'bars' => 16], ['diameter_mm' => 16, 'bars' => 7]],
            $summary->barsByDiameter()
        );

        $totals = $summary->toArray()['totals'];
        Assert::same(104, $totals['pieces']);
        Assert::same(261180, $totals['useful_mm']);
        Assert::same(276000, $totals['total_consumption_mm']);
        Assert::same(23 * 12000, $totals['total_consumption_mm']);
        Assert::same(10900, $totals['reusable_offcut_mm']);
        Assert::same(2940, $totals['scrap_mm']);
        Assert::true(abs($totals['utilisation_pct'] - 94.63) < 0.01);
        // 185.8 m of Ø12 ≈ 165.2 kg + 75.38 m of Ø16 ≈ 119.1 kg.
        Assert::true(abs($totals['weight_kg'] - 284.3) < 0.2, 'expected ≈ 284.3 kg, got ' . $totals['weight_kg']);

        $answer = $summary->answer();
        Assert::contains('104 pieces', $answer);
        Assert::contains('23 bars of 12 000 mm', $answer);
        Assert::contains('Ø12: 16', $answer);
        Assert::contains('Ø16: 7', $answer);
    },

    'every group is proven optimal and waste balances to the millimetre' => static function (): void {
        $plan = (new ResultValidator())->validate(fixture('job-12m.json'), real_plan())->toArray();

        foreach ($plan['groups'] as $group) {
            Assert::same('PROVEN_OPTIMAL', $group['optimality']);
            Assert::same($group['lower_bound_bars'], $group['bars_needed']);
            $balanced = $group['useful_mm'] + $group['kerf_loss_mm'] + $group['trim_loss_mm']
                + $group['reusable_offcut_mm'] + $group['scrap_mm'];
            Assert::same($group['bars_needed'] * 12000, $balanced);
        }
    },

    'a single missing cut is caught' => static function (): void {
        $plan = tampered(static function (array &$result): void {
            array_pop($result['groups'][0]['bars'][0]['pieces_mm']);
        });
        $thrown = Assert::throws(static fn () => (new ResultValidator())->validate(fixture('job-12m.json'), $plan));
        Assert::same('E3004', $thrown->errorCode);
    },

    'a wrong remainder is caught' => static function (): void {
        $plan = tampered(static function (array &$result): void {
            $result['groups'][0]['bars'][0]['remainder_mm'] += 1000;
        });
        $thrown = Assert::throws(static fn () => (new ResultValidator())->validate(fixture('job-12m.json'), $plan));
        Assert::same('E3004', $thrown->errorCode);
        Assert::contains('remainder', $thrown->detail);
    },

    'an offcut misclassified as reusable is caught' => static function (): void {
        $plan = tampered(static function (array &$result): void {
            foreach ($result['groups'] as &$group) {
                foreach ($group['bars'] as &$bar) {
                    $bar['reusable'] = true;
                }
            }
        });
        $thrown = Assert::throws(static fn () => (new ResultValidator())->validate(fixture('job-12m.json'), $plan));
        Assert::same('E3004', $thrown->errorCode);
        Assert::contains('offcut classification', $thrown->detail);
    },

    'a bar count that is not the number of bars returned is caught' => static function (): void {
        $plan = tampered(static function (array &$result): void {
            $result['groups'][0]['bars_used']++;
        });
        $thrown = Assert::throws(static fn () => (new ResultValidator())->validate(fixture('job-12m.json'), $plan));
        Assert::same('E3004', $thrown->errorCode);
    },

    'a plan that claims optimality it cannot prove is caught' => static function (): void {
        $plan = tampered(static function (array &$result): void {
            $result['groups'][0]['lower_bound_bars']--;
            $result['groups'][0]['optimality'] = 'PROVEN_OPTIMAL';
        });
        $thrown = Assert::throws(static fn () => (new ResultValidator())->validate(fixture('job-12m.json'), $plan));
        Assert::same('E3004', $thrown->errorCode);
    },

    'a missing group is caught' => static function (): void {
        $plan = tampered(static function (array &$result): void {
            array_pop($result['groups']);
        });
        $thrown = Assert::throws(static fn () => (new ResultValidator())->validate(fixture('job-12m.json'), $plan));
        Assert::same('E3004', $thrown->errorCode);
    },

    'an engine failure is surfaced, not silently accepted' => static function (): void {
        $thrown = Assert::throws(
            static fn () => (new ResultValidator())->validate(fixture('job-12m.json'), ['ok' => false, 'error' => 'invalid job: bad geometry'])
        );
        Assert::same('E3004', $thrown->errorCode);
    },

    'totals that disagree with the groups are caught' => static function (): void {
        $plan = tampered(static function (array &$result): void {
            $result['totals']['bars_used']--;
        });
        $thrown = Assert::throws(static fn () => (new ResultValidator())->validate(fixture('job-12m.json'), $plan));
        Assert::same('E3004', $thrown->errorCode);
        Assert::contains('totals', $thrown->detail);
    },

    'a demand length that was not cut is caught' => static function (): void {
        $job = fixture('job-12m.json');
        $job['groups'][0]['quantities'][1]++;   // one more 2 350 mm piece than the plan cuts
        $thrown = Assert::throws(static fn () => (new ResultValidator())->validate($job, real_plan()));
        Assert::same('E3004', $thrown->errorCode);
    },
];
