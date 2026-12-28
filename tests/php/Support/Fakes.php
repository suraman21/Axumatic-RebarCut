<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Import\BbsReader;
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
    /** @var list<array{method:string,path:string,sheet:int,mapping:array<string,int>,grade:string,unit:string}> */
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
        $this->calls[] = ['method' => 'inspect', 'path' => $path, 'sheet' => -1, 'mapping' => [], 'grade' => '', 'unit' => 'mm'];
        if ($this->failWith !== null) {
            throw $this->failWith;
        }
        return $this->inspectPayload;
    }

    public function parse(
        string $path,
        int $sheetIndex = 0,
        array $mapping = [],
        string $defaultGrade = '',
        string $lengthUnit = 'mm',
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
        ];
        if ($this->failWith !== null) {
            throw $this->failWith;
        }
        return $this->parsePayload;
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
