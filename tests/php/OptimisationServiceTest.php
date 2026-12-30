<?php

declare(strict_types=1);

use App\Import\ImportException;
use App\Import\RowValidator;
use App\Job\JobBuilder;
use App\Job\OptimisationService;
use App\Job\ResultValidator;
use App\Process\ProcessException;
use App\Process\ProcessResult;
use Tests\Assert;

require_once __DIR__ . '/Support/Fakes.php';

use function Tests\Support\fixture;

/**
 * The whole chain, with the two things a sandbox cannot run replaced by
 * recorded output from the real reader and the real solver:
 *
 *   parsed.json → RowValidator → JobBuilder → job JSON → engine-12m.json → ResultValidator
 */
function service(\Tests\Support\FakeRunner $runner, ?\Tests\Support\FakeBbsReader $reader = null): OptimisationService
{
    return new OptimisationService(
        $reader ?? new \Tests\Support\FakeBbsReader([], fixture('parsed.json')),
        $runner,
        new RowValidator(),
        new JobBuilder(),
        new ResultValidator(),
        sys_get_temp_dir() . '/axumatic-rebarcut-test-jobs',
    );
}

return [
    'a schedule with unstated units waits for the answer instead of guessing' => static function (): void {
        $parsed = fixture('parsed.json');
        $parsed['units'] = [
            'length' => 'm',
            'unit' => 'm',
            'source' => 'magnitude',
            'ambiguous' => true,
            'header' => 'Cutting Length',
            'samples' => [['raw' => '2.45', 'readings' => ['mm' => 2, 'cm' => 24, 'm' => 2450]]],
        ];
        $parsed['attention'] = [['code' => 'length_unit_ambiguous', 'kind' => 'unit']];
        $parsed['columns'] = [
            'length_mm' => ['column' => 6, 'header' => 'Cutting Length', 'match' => 'exact', 'unit' => 'm'],
        ];

        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR)),
        ]);
        $reader = new \Tests\Support\FakeBbsReader([], $parsed);

        $thrown = Assert::throws(static fn () => service($runner, $reader)->plan('/x.xlsx', ['stock_len_mm' => 12000]));
        Assert::same('E2009', $thrown->errorCode);
        // The refusal carries the question itself, so the operator sees the
        // schedule's own numbers rather than a generic sentence.
        Assert::contains('Which unit is 2.45 in?', $thrown->detail);
        Assert::same(0, count($runner->calls), 'the engine is not started on a guessed unit');

        // With the answer in hand the same schedule solves.
        $answered = $parsed;
        $answered['units'] = ['length' => 'mm', 'unit' => 'mm', 'source' => 'answer', 'ambiguous' => false];
        $answered['attention'] = [];
        $run = service($runner, new \Tests\Support\FakeBbsReader([], $answered))->plan('/x.xlsx', [
            'stock_len_mm' => 12000,
            'length_unit' => 'mm',
        ]);
        Assert::same(23, $run['summary']['bars_needed']);
    },

    'a column the reader is not sure of stops the plan, in the reader\'s words' => static function (): void {
        $parsed = fixture('parsed.json');
        $parsed['columns']['diameter_mm']['confidence'] = 'low';
        $parsed['attention'] = [[
            'code' => 'column_conflict',
            'kind' => 'columns',
            'severity' => 'action',
            'field' => 'diameter_mm',
            'confidence' => 'low',
            'match' => 'inferred',
            'column' => 1,
            'header' => 'Col 3',
            'samples' => ['12', '16', '20'],
            'question' => 'Which column holds the bar diameter?',
            'suggested' => 1,
            'options' => [
                ['column' => 1, 'header' => 'Col 3', 'samples' => ['12', '16', '20'], 'chosen' => true],
            ],
        ]];

        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR)),
        ]);
        $reader = new \Tests\Support\FakeBbsReader([], $parsed);

        $thrown = Assert::throws(static fn () => service($runner, $reader)->plan('/x.xlsx', ['stock_len_mm' => 12000]));
        Assert::same('E2009', $thrown->errorCode);
        Assert::same('Which column holds the bar diameter?', $thrown->detail);
        Assert::same(0, count($runner->calls), 'no steel is cut on a guessed column');

        // Answering it in the same request lets the plan through.
        $answered = $parsed;
        $answered['attention'] = [];
        $answered['columns']['diameter_mm']['confidence'] = 'high';
        $answered['columns']['diameter_mm']['match'] = 'confirmed';
        $answering = new \Tests\Support\FakeBbsReader([], $answered);
        $run = service($runner, $answering)->plan('/x.xlsx', [
            'stock_len_mm' => 12000,
            'mapping' => ['diameter_mm' => 1],
        ]);
        Assert::same(23, $run['summary']['bars_needed']);
        Assert::same(['diameter_mm' => 1], $answering->calls[0]['mapping']);
    },

    'the repeats answer and the mapping travel with the plan request' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR)),
        ]);
        $reader = new \Tests\Support\FakeBbsReader([], fixture('parsed.json'));

        service($runner, $reader)->plan('/x.xlsx', [
            'stock_len_mm' => 12000,
            'length_unit' => 'mm',
            'dedupe' => 'drop',
            'mapping' => ['quantity' => 3],
        ]);
        $call = $reader->calls[0];
        Assert::same('drop', $call['dedupe']);
        Assert::same(['quantity' => 3], $call['mapping']);
        Assert::same('mm', $call['unit']);
    },

    'the sheet and the unit are only passed to the reader when asked for' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR)),
            new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR)),
        ]);
        $reader = new \Tests\Support\FakeBbsReader([], fixture('parsed.json'));

        service($runner, $reader)->plan('/x.xlsx', ['stock_len_mm' => 12000]);
        $call = $reader->calls[count($reader->calls) - 1];
        Assert::null($call['sheet'], 'no sheet named: the reader chooses');
        Assert::null($call['unit'], 'no unit named: the reader infers');

        service($runner, $reader)->plan('/x.xlsx', ['stock_len_mm' => 12000, 'sheet_index' => 2, 'length_unit' => 'cm']);
        $call = $reader->calls[count($reader->calls) - 1];
        Assert::same(2, $call['sheet']);
        Assert::same('cm', $call['unit']);
    },

    'the footing schedule becomes 23 bars of 12 m' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR)),
        ]);

        $run = service($runner)->plan('/schedules/footing.xlsx', ['stock_len_mm' => 12000]);

        Assert::same(23, $run['summary']['bars_needed']);
        Assert::same(104, $run['preview']['summary']['pieces']);
        Assert::same(8, count($run['preview']['rows']));
        Assert::contains('23 bars of 12 000 mm', $run['summary']['answer']);
        Assert::same(64, strlen($run['job_fingerprint']));

        // The job the engine was asked to solve is the fixture the result belongs to.
        Assert::same(fixture('job-12m.json'), $run['job']);
    },

    'the engine is started once, on demand, with the job written to disk' => static function (): void {
        $captured = null;
        $runner = new \Tests\Support\FakeRunner([
            static function (array $arguments) use (&$captured): ProcessResult {
                $jobPath = $arguments[array_search('--job', $arguments, true) + 1];
                $captured = json_decode((string) file_get_contents($jobPath), true);
                return new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR));
            },
        ]);

        service($runner)->plan('/schedules/footing.xlsx', []);

        Assert::same(1, count($runner->calls), 'no retries, no background worker');
        Assert::same('-m', $runner->calls[0]['arguments'][0]);
        Assert::same('optimizer.cli', $runner->calls[0]['arguments'][1]);
        Assert::true(in_array('--time-budget', $runner->calls[0]['arguments'], true));
        Assert::same(fixture('job-12m.json'), $captured, 'the job file is the documented contract');
        Assert::same(60.0, $runner->calls[0]['timeout'], 'wall deadline, not the solver budget');
    },

    'the job file is deleted whether or not the engine succeeds' => static function (): void {
        $directory = sys_get_temp_dir() . '/axumatic-rebarcut-test-jobs';
        $runner = new \Tests\Support\FakeRunner([
            static function (array $arguments): ProcessResult {
                $jobPath = $arguments[array_search('--job', $arguments, true) + 1];
                throw new RuntimeException('engine vanished: ' . $jobPath);
            },
        ]);

        Assert::throws(static fn () => service($runner)->plan('/schedules/footing.xlsx', []));
        $leftovers = glob($directory . '/job-*.json') ?: [];
        Assert::same([], $leftovers, 'no job files may be left behind');
    },

    'an engine that returns nothing is an E3004, never an empty plan' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([new ProcessResult(0, '')]);
        $thrown = Assert::throws(static fn () => service($runner)->plan('/schedules/footing.xlsx', []));
        Assert::same('E3004', $thrown->errorCode);
        Assert::contains('no readable result', $thrown->detail);
    },

    'a timeout becomes E3003 so the UI can suggest a smaller schedule' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(-1, '', '', timedOut: true, durationMs: 60000),
        ]);
        $thrown = Assert::throws(static fn () => service($runner)->plan('/schedules/footing.xlsx', []));
        Assert::same('E3003', $thrown->errorCode);
    },

    'a broken interpreter is E3005 and keeps the operator hint' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([
            static function (array $arguments): ProcessResult {
                throw new ProcessException('Failed to start the Python interpreter: check PYTHON_BIN in .env.');
            },
        ]);

        $thrown = Assert::throws(static fn () => service($runner)->plan('/schedules/footing.xlsx', []));
        Assert::same('E3005', $thrown->errorCode);
        Assert::true($thrown instanceof ProcessException);
        Assert::contains('PYTHON_BIN', $thrown->getMessage());
    },

    'a child killed mid-run is E3005 with the exit code, not a corrupt result' => static function (): void {
        // 137 = 128 + SIGKILL: the OOM killer or a hosting watchdog, not a bug
        // in the schedule. Reporting E3004 would blame the data.
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(137, '', 'Killed', durationMs: 900),
        ]);

        $thrown = Assert::throws(static fn () => service($runner)->plan('/schedules/footing.xlsx', []));
        Assert::same('E3005', $thrown->errorCode);
        Assert::contains('exit 137', $thrown->getMessage());
        Assert::contains('Killed', $thrown->getMessage());
    },

    'the engine refusing the job is E3001 with the engine\'s own sentence' => static function (): void {
        // python -m optimizer.cli exits 2 and writes {"ok": false, "error": …} when
        // a cut cannot fit the chosen stock. That is the operator's to fix, so it
        // must arrive as E3001, not as "the engine is not available".
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(2, json_encode(
                ['ok' => false, 'error' => 'a 14 500 mm cut does not fit in 12 000 mm stock'],
                JSON_THROW_ON_ERROR
            )),
        ]);

        $thrown = Assert::throws(static fn () => service($runner)->plan('/schedules/footing.xlsx', []));
        Assert::same('E3001', $thrown->errorCode);
        Assert::contains('14 500 mm cut', $thrown->detail);
    },

    'a truncated or corrupt payload is E3004, never a half-read plan' => static function (): void {
        foreach ([
            'cut off mid-object' => '{"ok": true, "result": {"groups": [',
            'not json at all' => 'Traceback (most recent call last): ...',
            'json but not an object' => '"ok"',
        ] as $label => $stdout) {
            $runner = new \Tests\Support\FakeRunner([new ProcessResult(0, $stdout)]);
            $thrown = Assert::throws(static fn () => service($runner)->plan('/schedules/footing.xlsx', []), $label);
            Assert::same('E3004', $thrown->errorCode, $label);
        }

        // A capped stdout is never parsed either: a partial list is worse than
        // no list, because it looks plausible.
        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR), stdoutTruncated: true),
        ]);
        $thrown = Assert::throws(static fn () => service($runner)->plan('/schedules/footing.xlsx', []));
        Assert::same('E3004', $thrown->errorCode, 'truncated stdout');
    },

    'the result file is read when stdout is empty' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([
            static function (array $arguments): ProcessResult {
                $resultPath = $arguments[array_search('--out', $arguments, true) + 1];
                file_put_contents($resultPath, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR));
                return new ProcessResult(0, '');
            },
        ]);

        $run = service($runner)->plan('/schedules/footing.xlsx', []);
        Assert::same(23, $run['summary']['bars_needed']);
    },

    'explicitly accepted rows limit what is optimised' => static function (): void {
        // One row only: 16 × 2 350 mm in Ø12. Four bars of 12 m carry all of it.
        $engine = [
            'ok' => true,
            'result' => [
                'groups' => [[
                    'diameter' => 12, 'grade' => 'B500BWR', 'bars_used' => 4, 'total_pieces' => 16,
                    'useful_mm' => 37600, 'kerf_loss_mm' => 80, 'trim_loss_mm' => 80,
                    'reusable_offcut_mm' => 10240, 'scrap_mm' => 0, 'total_consumption_mm' => 48000,
                    'utilisation_pct' => 78.33, 'waste_pct' => 0.33, 'lower_bound_bars' => 4,
                    'lp_bound' => 3.14, 'optimality' => 'PROVEN_OPTIMAL', 'gap_pct' => 0.0,
                    'solver' => 'column-generation (ortools 9.15.6755)', 'runtime_s' => 0.02,
                    'patterns_generated' => 1, 'cg_iterations' => 1, 'converged' => true,
                    'error' => null,
                    'bars' => array_fill(0, 4, [
                        'pieces_mm' => [2350, 2350, 2350, 2350],
                        'remainder_mm' => 2560,
                        'reusable' => true,
                        'utilisation_pct' => 78.33,
                    ]),
                ]],
                'totals' => [
                    'bars_used' => 4, 'useful_mm' => 37600, 'kerf_loss_mm' => 80, 'trim_loss_mm' => 80,
                    'reusable_offcut_mm' => 10240, 'scrap_mm' => 0, 'total_consumption_mm' => 48000,
                    'utilisation_pct' => 78.33, 'waste_pct' => 0.33,
                ],
            ],
        ];

        $runner = new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode($engine, JSON_THROW_ON_ERROR)),
        ]);

        $run = service($runner)->plan('/schedules/footing.xlsx', ['accept_source_rows' => [4]]);

        Assert::same(1, count($run['job']['groups']));
        Assert::same([16], $run['job']['groups'][0]['quantities']);
        Assert::same(4, $run['summary']['bars_needed']);
        Assert::same(4, $run['summary']['totals']['reusable_offcuts']);
        Assert::same(10240, $run['summary']['totals']['reusable_offcut_mm']);
    },

    'accepting no rows is refused before the engine runs' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([]);
        $thrown = Assert::throws(static fn () => service($runner)->plan('/schedules/footing.xlsx', ['accept_source_rows' => [999]]));
        Assert::same('E2004', $thrown->errorCode);
        Assert::same(0, count($runner->calls), 'the engine must not be started for an empty selection');
    },

    'inspect returns sheets and a preview, without solving' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([]);
        $reader = new \Tests\Support\FakeBbsReader(
            ['format' => 'xlsx', 'sheets' => [['index' => 0, 'name' => 'Reinforcement Schedule']]],
            fixture('parsed.json')
        );

        $result = service($runner, $reader)->inspect('/schedules/footing.xlsx');

        Assert::same('xlsx', $result['format']);
        Assert::same(1, count($result['sheets']));
        Assert::same(104, $result['preview']['summary']['pieces']);
        Assert::same(0, count($runner->calls));
    },

    'inspect can skip the preview and just list sheets' => static function (): void {
        $runner = new \Tests\Support\FakeRunner([]);
        $reader = new \Tests\Support\FakeBbsReader(['format' => 'xlsx', 'sheets' => []], fixture('parsed.json'));

        $result = service($runner, $reader)->inspect('/schedules/footing.xlsx', ['sheet_index' => -1]);
        Assert::null($result['preview']);
        Assert::same([], array_filter($reader->calls, static fn (array $call): bool => $call['method'] === 'parse'));
    },

    'the fingerprint lets an identical request reuse a stored plan' => static function (): void {
        $first = service(new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR)),
        ]))->plan('/schedules/footing.xlsx', []);

        $second = service(new \Tests\Support\FakeRunner([
            new ProcessResult(0, json_encode(fixture('engine-12m.json'), JSON_THROW_ON_ERROR)),
        ]))->plan('/schedules/footing.xlsx', ['stock_len_mm' => '12000']);

        Assert::same($first['job_fingerprint'], $second['job_fingerprint']);
    },
];
