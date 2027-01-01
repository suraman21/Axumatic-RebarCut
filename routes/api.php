<?php

// Inactive Laravel scaffold. Existing /api routes remain in public/index.php
// until they are ported with their JSON envelopes, auth and ownership checks.

declare(strict_types=1);

use App\Http\Health;
use App\Process\ProcessException;
use App\Process\PythonRunner;
use App\Support\Config;
use App\Support\Database;
use Illuminate\Support\Facades\Route;

Route::get('/health', static function () {
    $config = Config::load(base_path('config/app.php'));
    $snapshot = Health::snapshot(
        $config,
        static function () use ($config): array {
            if (!function_exists('proc_open')) {
                return Health::pythonExists($config->getString('python.bin'));
            }

            $runner = PythonRunner::fromConfig($config);
            try {
                $result = $runner->run(
                    [$runner->scriptPath(['optimizer', 'health_probe.py'])],
                    (float) $config->getInt('python.health_timeout_s', 15),
                );
            } catch (ProcessException $error) {
                return ['ok' => false, 'executed' => false, 'detail' => $error->getMessage()];
            }

            return Health::parseProbe($result, $config->getString('python.bin'));
        },
        static fn (): array => Database::ping($config),
    );

    return response()->json($snapshot, $snapshot['status'] === 'ok' ? 200 : 503);
});
