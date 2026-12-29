<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Import\BbsReader;
use App\Job\ResultValidator;
use App\Import\ImportException;
use App\Process\ProcessResult;
use App\Process\ProcessRunner;

/**
 * Test doubles for the two things the sandbox cannot run: a child process and
 * the reader that spawns one.
 *
 * The payloads they replay are recorded from the real Python reader and the
 * real engine against tests/fixtures/bbs/footing-schedule.xlsx, so the PHP side
 * is exercised with production-shaped input rather than hand-written JSON.
 */
final class FakeRunner implements ProcessRunner
{
    /** @var list<array{arguments:list<string>,timeout:?float}> */
    public array $calls = [];

    /** @param list<ProcessResult|\Closure(list<string>):ProcessResult> $results */
    public function __construct(private array $results = [])
    {
    }

    public function queue(ProcessResult|\Closure $result): void
    {
        $this->results[] = $result;
    }

    public function run(array $arguments, ?float $timeoutS = null): ProcessResult
    {
        $this->calls[] = ['arguments' => $arguments, 'timeout' => $timeoutS];
        if ($this->results === []) {
            throw new \RuntimeException('FakeRunner ran out of scripted results');
        }
        $next = array_shift($this->results);
        if ($next instanceof \Closure) {
            return $next($arguments);
        }
        return $next;
    }

    /** @return array{arguments:list<string>,timeout:?float}|null */
    public function lastCall(): ?array
    {
        return $this->calls === [] ? null : $this->calls[count($this->calls) - 1];
    }
}

final class FakeBbsReader implements BbsReader
{
    /** @var list<array{method:string,path:string,sheet:int,mapping:array<string,int>,grade:string,unit:string,dedupe:string}> */
    public array $calls = [];

    /**
     * @param array<string,mixed> $inspectPayload
     * @param array<string,mixed> $parsePayload
     */
    public function __construct(
        private array $inspectPayload = [],
        private array $parsePayload = [],
        private ?ImportException $failWith = null,
        private ?ImportException $failParseWith = null,
    ) {
    }

    public function inspect(string $path): array
    {
        $this->calls[] = ['method' => 'inspect', 'path' => $path, 'sheet' => -1, 'mapping' => [], 'grade' => '', 'unit' => null, 'dedupe' => ''];
        if ($this->failWith !== null) {
            throw $this->failWith;
        }
        return $this->inspectPayload;
    }

    public function parse(
        string $path,
        ?int $sheetIndex = null,
        array $mapping = [],
        string $defaultGrade = '',
        ?string $lengthUnit = null,
        ?string $dedupe = null,
        ?string $incomplete = null,
    ): array {
        if ($this->failParseWith !== null) {
            throw $this->failParseWith;
        }
        $this->calls[] = [
            'method' => 'parse',
            'path' => $path,
            'sheet' => $sheetIndex,
            'mapping' => $mapping,
            'grade' => $defaultGrade,
            'unit' => $lengthUnit,
            'dedupe' => $dedupe ?? '',
            'incomplete' => $incomplete ?? '',
        ];
        if ($this->failWith !== null) {
            throw $this->failWith;
        }

        // The real reader stops asking once the operator answers: a `table_incomplete`
        // note loses its question and becomes a warning to look at. The fake has to
        // do the same, or every caller would be asked the same question for ever.
        $payload = $this->parsePayload;
        if ($incomplete === 'include_rest' && is_array($payload['attention'] ?? null)) {
            foreach ($payload['attention'] as $index => $item) {
                if (!is_array($item) || ($item['code'] ?? '') !== 'table_incomplete') {
                    continue;
                }
                unset($payload['attention'][$index]['question'], $payload['attention'][$index]['options']);
                $payload['attention'][$index]['severity'] = 'warn';
            }
            $payload['answers']['incomplete'] = 'include_rest';
        }

        return $payload;
    }
}

/** Load a committed fixture as a decoded array. */
function fixture(string $name): array
{
    $path = __DIR__ . '/../../fixtures/bbs/' . $name;
    $raw = @file_get_contents($path);
    if ($raw === false) {
        throw new \RuntimeException('missing fixture: ' . $path);
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new \RuntimeException('fixture is not JSON: ' . $path);
    }
    return $decoded;
}

/**
 * A stored plan in exactly the shape `SchedulesApi::plan()['plan']` has, built
 * from the recorded reader/engine fixtures. `$which` picks the stock length
 * (`'12m'`, `'6m'`).
 *
 * @return array<string,mixed>
 */
function plan(string $which = '12m'): array
{
    $job = fixture('job-' . $which . '.json');
    $summary = (new ResultValidator())->validate($job, fixture('engine-' . $which . '.json'))->toArray();

    return [
        'id' => '9c1e7d0b4a5f4c2e9b8d6a1f3c7e5d24',
        'upload_id' => '2f7c9a41b0e34d6f8a1c5d0e7b9a2c33',
        'filename' => 'axumatic-footing-reinforcement-schedule.xlsx',
        'created_at' => '2026-12-28T09:15:04Z',
        'stock_len_mm' => (int) ($job['stock_len_mm'] ?? 0),
        'params' => [
            'stock_len_mm' => (int) ($job['stock_len_mm'] ?? 0),
            'kerf_mm' => (int) ($job['kerf_mm'] ?? 0),
            'trim_mm' => (int) ($job['trim_mm'] ?? 0),
            'min_reusable_offcut_mm' => (int) ($job['min_reusable_offcut_mm'] ?? 0),
            'sheet_index' => 0,
            'default_grade' => 'B500BWR',
            'length_unit' => 'mm',
        ],
        'preview' => $summary['preview'] ?? [],
        'answer' => (string) ($summary['answer'] ?? ''),
        'optimality' => array_values(array_unique(array_map(
            static fn (array $group): string => (string) ($group['optimality'] ?? ''),
            $summary['groups'] ?? []
        ))),
        'groups' => $summary['groups'] ?? [],
        'totals' => $summary['totals'] ?? [],
        'fingerprint' => 'abc123def456',
    ];
}
