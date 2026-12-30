<?php

declare(strict_types=1);

use App\Http\Health;
use App\Process\ProcessResult;
use App\Support\Config;
use Tests\Assert;

function rc_health_config(): Config
{
    return new Config([
        'app' => ['name' => 'Axumatic RebarCut', 'env' => 'local', 'debug' => true],
        'python' => ['bin' => '/fake/python', 'project_root' => '/fake/root', 'time_budget_s' => 30],
        'db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => 'rebar'],
        'limits' => ['max_upload_bytes' => 10485760, 'max_rows' => 20000],
    ]);
}

return [
    'reports ok when every check passes' => static function (): void {
        $snapshot = Health::snapshot(
            rc_health_config(),
            static fn (): array => ['ok' => true],
            static fn (): array => ['ok' => true],
        );
        Assert::same('ok', $snapshot['status']);
        Assert::same('local', $snapshot['app']['env']);
        Assert::same(30, $snapshot['engine']['time_budget_s']);
        Assert::contains('mysql:host=127.0.0.1', $snapshot['database']['dsn']);
    },

    'reports degraded when the engine is missing' => static function (): void {
        $snapshot = Health::snapshot(
            rc_health_config(),
            static fn (): array => ['ok' => false, 'detail' => 'Interpreter not found'],
            static fn (): array => ['ok' => true],
        );
        Assert::same('degraded', $snapshot['status']);
        Assert::same('Interpreter not found', $snapshot['engine']['detail']);
    },

    'reports degraded when the database is unreachable' => static function (): void {
        $snapshot = Health::snapshot(
            rc_health_config(),
            static fn (): array => ['ok' => true],
            static fn (): array => ['ok' => false, 'detail' => 'Access denied'],
        );
        Assert::same('degraded', $snapshot['status']);
    },

    'a throwing check degrades instead of crashing' => static function (): void {
        $snapshot = Health::snapshot(
            rc_health_config(),
            static fn (): array => ['ok' => true],
            static function (): array {
                throw new RuntimeException('driver missing');
            },
        );
        Assert::same('degraded', $snapshot['status']);
        Assert::contains('driver missing', (string) $snapshot['database']['detail']);
    },

    'parseProbe accepts a healthy probe payload' => static function (): void {
        $payload = json_encode([
            'ok' => true, 'python' => '3.12.4', 'ortools' => '9.15.6755',
            'solvers' => ['glop' => true, 'scip' => true, 'cbc' => true], 'error' => null,
        ]);
        $result = Health::parseProbe(new ProcessResult(0, (string) $payload), 'C:/venv/python.exe');
        Assert::true($result['ok'], 'expected a healthy engine');
        Assert::same('3.12.4', $result['python']);
        Assert::same('9.15.6755', $result['ortools']);
        Assert::true($result['executed']);
        Assert::same('C:/venv/python.exe', $result['executable']);
        Assert::true($result['solvers']['glop']);
    },

    'parseProbe fails when OR-Tools is missing' => static function (): void {
        $payload = json_encode([
            'ok' => false, 'python' => '3.12.4', 'ortools' => null,
            'error' => 'ModuleNotFoundError: No module named ortools',
        ]);
        $result = Health::parseProbe(new ProcessResult(1, (string) $payload), 'C:/venv/python.exe');
        Assert::false($result['ok']);
        Assert::contains('ortools', strtolower((string) $result['detail']));
    },

    'parseProbe fails when the LP solver is unavailable' => static function (): void {
        $payload = json_encode([
            'ok' => true, 'python' => '3.12.4', 'ortools' => '9.15.6755',
            'solvers' => ['glop' => false, 'scip' => true, 'cbc' => true],
        ]);
        $result = Health::parseProbe(new ProcessResult(0, (string) $payload), 'python');
        Assert::false($result['ok']);
        Assert::contains('GLOP', (string) $result['detail']);
    },

    'parseProbe reports a timeout instead of pretending success' => static function (): void {
        $result = Health::parseProbe(new ProcessResult(-1, timedOut: true, durationMs: 15000), 'python');
        Assert::false($result['ok']);
        Assert::contains('timed out', (string) $result['detail']);
    },

    'parseProbe handles an interpreter that printed something else' => static function (): void {
        $result = Health::parseProbe(new ProcessResult(1, 'Fatal error: something', 'trace'), 'python');
        Assert::false($result['ok']);
        Assert::contains('did not return JSON', (string) $result['detail']);
    },

    'pythonExists rejects an empty path with an actionable message' => static function (): void {
        $result = Health::pythonExists('');
        Assert::false($result['ok']);
        Assert::contains('PYTHON_BIN', (string) $result['detail']);
    },

    'pythonExists rejects a path that does not exist' => static function (): void {
        $result = Health::pythonExists('/definitely/not/here/python');
        Assert::false($result['ok']);
        Assert::contains('not found', strtolower((string) $result['detail']));
    },

    'pythonExists accepts a real file and says it did not execute it' => static function (): void {
        $dir = sys_get_temp_dir();
        $file = $dir . '/rc_fake_python_' . getmypid();
        file_put_contents($file, "#!/bin/sh\n");
        try {
            $result = Health::pythonExists($file);
            Assert::true($result['ok'], 'expected the file to be accepted');
            Assert::contains('not executed', (string) $result['detail']);
        } finally {
            @unlink($file);
        }
    },
];
