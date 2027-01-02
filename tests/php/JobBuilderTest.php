<?php

declare(strict_types=1);

use App\Import\ImportException;
use App\Import\RowValidator;
use App\Import\ScheduleRow;
use App\Job\JobBuilder;
use App\Job\JobRequest;
use Tests\Assert;

require_once __DIR__ . '/Support/Fakes.php';

use function Tests\Support\fixture;

/** @return list<ScheduleRow> */
function bbs_rows(): array
{
    return (new RowValidator())->review(fixture('parsed.json'))->importableRows();
}

function row(int $dia, int $length, int $qty, string $grade = 'B500BWR', int $sourceRow = 2): ScheduleRow
{
    return new ScheduleRow($sourceRow, '', 'M1', $dia, $length, $qty, $grade, null, '', [], []);
}

return [
    'the real schedule produces exactly the fixture job' => static function (): void {
        $job = (new JobBuilder())->build(bbs_rows(), JobRequest::checked(12000, 5, 20, 1000));

        Assert::same(fixture('job-12m.json'), $job, 'job must match the document the engine was recorded against');
        Assert::same(1, $job['schema']);
        Assert::same(12000, $job['stock_len_mm']);
        Assert::same(2, count($job['groups']), 'one group per diameter');
        Assert::same([2950, 2350], $job['groups'][0]['lengths'], 'longest cut first');
        Assert::same([12, 64], $job['groups'][0]['quantities'], 'identical lengths are merged');
    },

    'a different stock length changes only the stock field' => static function (): void {
        $six = (new JobBuilder())->build(bbs_rows(), JobRequest::checked(6000, 5, 20, 1000));
        $twelve = (new JobBuilder())->build(bbs_rows(), JobRequest::checked(12000, 5, 20, 1000));

        Assert::same(6000, $six['stock_len_mm']);
        Assert::same($twelve['groups'], $six['groups']);
    },

    'grades are never mixed inside a group' => static function (): void {
        $job = (new JobBuilder())->build(
            [row(12, 2350, 4, 'B500BWR'), row(12, 2350, 6, 'B400BWR'), row(16, 2350, 1, 'B500BWR')],
            JobRequest::checked(12000, 5, 20, 1000)
        );
        Assert::same(3, count($job['groups']));
        Assert::same('B400BWR', $job['groups'][0]['grade']);
        Assert::same(6, $job['groups'][0]['quantities'][0]);
    },

    'a cut longer than the bar names the offending row and suggests stock' => static function (): void {
        $thrown = Assert::throws(
            static fn () => (new JobBuilder())->build(
                [row(12, 12500, 2), row(16, 3035, 4)],
                JobRequest::checked(12000, 5, 20, 1000)
            ),
            'expected a geometry exception'
        );

        Assert::same(ImportException::class, $thrown::class);
        Assert::same('E3001', $thrown->errorCode);
        Assert::contains('M1 Ø12 row 2 needs 12 500 mm', $thrown->detail);
        Assert::contains('bar has 11 980 mm', $thrown->detail);
        Assert::contains('at least 13 000 mm', $thrown->detail);
        Assert::same(12000, $thrown->context['chosen_stock_len_mm']);
        Assert::same(12525, $thrown->context['required_stock_len_mm']);
        Assert::same(13000, $thrown->context['minimum_stock_len_mm']);
    },

    'a stock-fit refusal keeps the worksheet and source row' => static function (): void {
        $row = new ScheduleRow(
            6, 'SR-002-C', 'M1', 16, 12500, 2, 'B500BWR', null, '', [], [],
            0, 'Workshop Register'
        );
        $thrown = Assert::throws(
            static fn () => (new JobBuilder())->build(
                [$row], JobRequest::checked(12000, 5, 20, 1000)
            )
        );
        Assert::same('E3001', $thrown->errorCode);
        Assert::contains('sheet “Workshop Register” row 6', $thrown->detail);
        Assert::contains('12 500 mm', $thrown->detail);
    },

    'many offending rows are summarised, not listed' => static function (): void {
        $rows = [];
        for ($i = 0; $i < 8; $i++) {
            $rows[] = row(12, 13000 + $i, 1, 'B500BWR', 2 + $i);
        }
        $thrown = Assert::throws(
            static fn () => (new JobBuilder())->build($rows, JobRequest::checked(12000, 5, 20, 1000))
        );
        Assert::contains('(and 3 more)', $thrown->detail);
    },

    'flagged rows are ignored, and a schedule of only flagged rows is refused' => static function (): void {
        $flagged = new ScheduleRow(2, '', 'M1', null, 2350, 4, 'B500BWR', null, '', [], [
            ['field' => 'diameter_mm', 'code' => 'empty', 'value' => '', 'message' => 'Diameter is empty'],
        ]);

        $job = (new JobBuilder())->build([row(12, 2350, 4), $flagged], JobRequest::checked(12000, 5, 20, 1000));
        Assert::same([4], $job['groups'][0]['quantities']);

        $thrown = Assert::throws(
            static fn () => (new JobBuilder())->build([$flagged], JobRequest::checked(12000, 5, 20, 1000))
        );
        Assert::same('E2004', $thrown->errorCode);
    },

    'group and piece caps stop a runaway schedule' => static function (): void {
        $rows = [];
        foreach ([6, 8, 10] as $dia) {
            $rows[] = row($dia, 2000, 1);
        }
        $groupsThrown = Assert::throws(
            static fn () => (new JobBuilder(maxGroups: 2))->build($rows, JobRequest::checked(12000, 5, 20, 1000))
        );
        Assert::same('E2007', $groupsThrown->errorCode);

        $piecesThrown = Assert::throws(
            static fn () => (new JobBuilder(maxPieces: 5))->build([row(12, 2000, 6)], JobRequest::checked(12000, 5, 20, 1000))
        );
        Assert::same('E2007', $piecesThrown->errorCode);
        Assert::contains('6 pieces is over the 5-piece limit', $piecesThrown->detail);
    },

    'the fingerprint is stable and changes with the stock length' => static function (): void {
        $a = (new JobBuilder())->build(bbs_rows(), JobRequest::checked(12000, 5, 20, 1000));
        $b = (new JobBuilder())->build(bbs_rows(), JobRequest::checked(12000, 5, 20, 1000));
        $c = (new JobBuilder())->build(bbs_rows(), JobRequest::checked(6000, 5, 20, 1000));

        Assert::same(JobBuilder::fingerprint($a), JobBuilder::fingerprint($b));
        Assert::true(JobBuilder::fingerprint($a) !== JobBuilder::fingerprint($c));
        Assert::same(64, strlen(JobBuilder::fingerprint($a)));
        Assert::same(JobBuilder::toJson($a), JobBuilder::toJson($b));
    },

    'suggested stock rounds up to a length a supplier sells' => static function (): void {
        Assert::same(13000, JobBuilder::roundUpTo500(12520));
        Assert::same(12000, JobBuilder::roundUpTo500(12000));
        Assert::same(12500, JobBuilder::roundUpTo500(12401));
    },
];
