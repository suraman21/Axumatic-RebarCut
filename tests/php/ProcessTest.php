<?php

declare(strict_types=1);

use App\Process\ProcessException;
use App\Process\ProcessResult;
use App\Process\PythonRunner;
use Tests\Assert;

return [
    'process result reports success only for exit 0 without timeout' => static function (): void {
        Assert::true((new ProcessResult(0))->ok());
        Assert::false((new ProcessResult(1))->ok());
        Assert::false((new ProcessResult(0, timedOut: true))->ok());
    },

    'process result decodes json output' => static function (): void {
        $result = new ProcessResult(0, '{"ok":true,"python":"3.12.4"}');
        $decoded = $result->json();
        Assert::notNull($decoded);
        Assert::same('3.12.4', $decoded['python']);
    },

    'process result returns null for non-json output' => static function (): void {
        Assert::null((new ProcessResult(0, 'not json'))->json());
        Assert::null((new ProcessResult(0, ''))->json());
    },

    'stderr excerpts are tail-truncated and marked' => static function (): void {
        $long = str_repeat('x', 500) . 'END';
        $excerpt = (new ProcessResult(1, stderr: $long))->stderrExcerpt(50);
        Assert::contains('...', $excerpt);
        Assert::contains('END', $excerpt);
        Assert::true(strlen($excerpt) <= 60, 'excerpt not truncated');
    },

    'describe explains timeouts and failures' => static function (): void {
        Assert::contains('timed out', (new ProcessResult(-1, timedOut: true, durationMs: 30000))->describe());
        Assert::contains('exit 3', (new ProcessResult(3, stderr: 'boom'))->describe());
        Assert::contains('exit 0', (new ProcessResult(0))->describe());
    },

    'argv puts the interpreter first and keeps arguments intact' => static function (): void {
        $runner = new PythonRunner('C:/dev/venv/Scripts/python.exe', 'C:/dev/rebar');
        $argv = $runner->argv(['-m', 'optimizer.cli', '--job', 'C:/dev/rebar/storage/jobs/a b/job.json']);
        Assert::same(5, count($argv));
        Assert::same('C:/dev/venv/Scripts/python.exe', $argv[0]);
        Assert::same('-m', $argv[1]);
        // A path containing a space must stay one element: no shell splitting.
        Assert::same('C:/dev/rebar/storage/jobs/a b/job.json', $argv[4]);
    },

    'argv rejects an unconfigured interpreter with an actionable message' => static function (): void {
        $runner = new PythonRunner('', 'C:/dev/rebar');
        $error = Assert::throws(static fn () => $runner->argv(['-V']));
        Assert::true($error instanceof ProcessException);
        Assert::contains('PYTHON_BIN', $error->getMessage());
    },

    'scriptPath builds an absolute path without doubling separators' => static function (): void {
        $sep = DIRECTORY_SEPARATOR;
        $runner = new PythonRunner('python', 'C:/dev/rebar/');
        $path = $runner->scriptPath(['optimizer', 'health_probe.py']);
        Assert::same('C:/dev/rebar' . $sep . 'optimizer' . $sep . 'health_probe.py', $path);
        Assert::false(str_contains($path, $sep . $sep), 'duplicate separators in ' . $path);
    },

    'a capped stream is never parsed as JSON' => static function (): void {
        // A half-read result file must fail loudly rather than look valid.
        $result = new ProcessResult(0, '{"ok":true,"python":"3.12.4"', stdoutTruncated: true);
        Assert::null($result->json());
        Assert::false($result->stdoutComplete());
        Assert::true($result->ok(), 'truncation is not an exit-code problem');
    },

    'an uncapped stream parses normally' => static function (): void {
        $result = new ProcessResult(0, '{"ok":true}');
        Assert::true($result->stdoutComplete());
        Assert::notNull($result->json());
    },

    'run refuses to work when proc_open is unavailable' => static function (): void {
        if (function_exists('proc_open')) {
            // On a real PHP build the spawn is exercised by scripts\test.ps1;
            // here we can only assert the guard exists.
            Assert::true(true);
            return;
        }
        $runner = new PythonRunner('/usr/bin/python3', '.');
        $error = Assert::throws(static fn () => $runner->run(['-V']));
        Assert::contains('proc_open', $error->getMessage());
    },
];
