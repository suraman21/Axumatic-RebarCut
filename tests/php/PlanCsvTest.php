<?php

declare(strict_types=1);

use App\Job\PlanCsv;
use App\Job\ResultValidator;
use Tests\Assert;

require_once __DIR__ . '/Support/Fakes.php';

use function Tests\Support\fixture;

/**
 * A plan array shaped exactly like `SchedulesApi::plan()['plan']`, built from the
 * recorded engine result so the CSV is tested against the real numbers.
 *
 * @return array<string,mixed>
 */
$plan = static function (string $filename = 'axumatic-footing-reinforcement-schedule.xlsx'): array {
    $summary = (new ResultValidator())
        ->validate(fixture('job-12m.json'), fixture('engine-12m.json'))
        ->toArray();

    return [
        'id' => '9c1e7d0b4a5f4c2e9b8d6a1f3c7e5d24',
        'filename' => $filename,
        'created_at' => '2026-12-28T09:15:04Z',
        'stock_len_mm' => 12000,
        'totals' => $summary['totals'],
        'groups' => $summary['groups'],
        'optimality' => ['PROVEN_OPTIMAL'],
    ];
};

return [
    'a partial plan carries that fact into the CSV' => static function () use ($plan): void {
        $complete = PlanCsv::render($plan());
        Assert::false(str_contains($complete, 'Coverage'), 'a complete plan says nothing about coverage');

        $partial = $plan();
        $partial['coverage'] = ['blocks_unread' => 1, 'pieces' => 28, 'rows' => 2, 'flagged_rows' => 0, 'tables' => 1];
        $csv = PlanCsv::render($partial);
        Assert::contains('Coverage,"Partial schedule:', $csv);
        Assert::contains('one block', $csv);
    },

    'the CSV names the stock bar count and the plan it belongs to' => static function () use ($plan): void {
        $csv = PlanCsv::render($plan());

        Assert::true(str_starts_with($csv, "\xEF\xBB\xBF"), 'expected a UTF-8 BOM for Excel');
        Assert::contains("Schedule,axumatic-footing-reinforcement-schedule.xlsx\r\n", $csv);
        Assert::contains("Plan id,9c1e7d0b4a5f4c2e9b8d6a1f3c7e5d24\r\n", $csv);
        Assert::contains("Stock bar length (mm),12000\r\n", $csv);
        Assert::contains("Stock bars required,23\r\n", $csv);
        Assert::contains("Pieces,104\r\n", $csv);
        Assert::contains("Steel utilisation (%),94.63\r\n", $csv);
        Assert::contains("Optimality,PROVEN_OPTIMAL\r\n", $csv);
        Assert::true(str_ends_with($csv, "\r\n"), 'expected a trailing CRLF');
    },

    'one line per stock bar, with the cuts a shearman reads out' => static function () use ($plan): void {
        $csv = PlanCsv::render($plan());

        Assert::contains("Diameter (mm),Grade,Bar,Cuts (mm),Pieces,Bar total (mm),Remainder (mm),Offcut\r\n", $csv);
        Assert::contains("12,B500BWR,1,2350 + 2350 + 2350 + 2350,4,9400,2560,reusable\r\n", $csv);
        Assert::contains("12,B500BWR,2,2950 + 2950 + 2950 + 2950,4,11800,160,scrap\r\n", $csv);

        // 23 bars in total: 11 lines of preamble + the column row + one row per bar.
        $lines = array_values(array_filter(explode("\r\n", $csv), static fn (string $line): bool => $line !== ''));
        Assert::same(23 + 12, count($lines), 'expected the preamble, the column row and one row per bar');
    },

    'a filename with a comma or a quote cannot break the table' => static function () use ($plan): void {
        $csv = PlanCsv::render($plan('Block B, "rev 2".xlsx'));

        Assert::contains('Schedule,"Block B, ""rev 2"".xlsx"' . "\r\n", $csv);
    },

    'a cell that looks like a formula is neutralised' => static function () use ($plan): void {
        $csv = PlanCsv::render($plan('=1+1'));

        Assert::contains("Schedule,'=1+1\r\n", $csv);
        Assert::false(str_contains($csv, "\r\n="), 'no cell may start with = after a line break');
    },

    'a schedule with no grade says so instead of leaving the column blank' => static function () use ($plan): void {
        // A blank cell beside Ø16 reads as "same grade as Ø12" in Excel — which
        // is exactly the mix-up a reinforcement plan must not invite.
        $document = $plan();
        foreach ($document['groups'] as $index => $group) {
            $document['groups'][$index]['grade'] = '';
        }

        $csv = PlanCsv::render($document);
        Assert::contains(',grade not given,', $csv);
    },

    'an empty plan still produces a readable file' => static function (): void {
        $csv = PlanCsv::render([]);

        Assert::contains("Stock bars required,0\r\n", $csv);
        Assert::contains("Steel utilisation (%),0.00\r\n", $csv);
        Assert::same(12, count(array_filter(explode("\r\n", $csv), static fn (string $l): bool => $l !== '')));
    },
];
