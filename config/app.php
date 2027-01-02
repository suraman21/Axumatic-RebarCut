<?php

/**
 * Application configuration. Values come from the environment (.env locally,
 * real environment variables on the server) with defaults that let the app
 * boot and report what is missing.
 */

declare(strict_types=1);

use App\Support\Env;

$base = dirname(__DIR__);
$storage = Env::get('STORAGE_PATH', '') ?: $base . '/storage';

return [
    'app' => [
        'name' => Env::get('APP_NAME', 'Axumatic RebarCut'),
        'env' => Env::get('APP_ENV', 'production'),
        'debug' => Env::getBool('APP_DEBUG', false),
        'url' => Env::get('APP_URL', 'http://127.0.0.1:8080'),
        'timezone' => Env::get('APP_TIMEZONE', 'UTC'),
    ],
    'paths' => [
        'base' => $base,
        'storage' => $storage,
        'uploads' => $storage . '/uploads',
        'jobs' => $storage . '/jobs',
        'results' => $storage . '/results',
        'logs' => $storage . '/logs',
    ],
    'db' => [
        'host' => Env::get('DB_HOST', '127.0.0.1'),
        'port' => Env::getInt('DB_PORT', 3306),
        'database' => Env::get('DB_DATABASE', 'axumatic_rebarcut'),
        'username' => Env::get('DB_USERNAME', 'root'),
        'password' => Env::get('DB_PASSWORD', ''),
        'charset' => 'utf8mb4',
    ],
    'python' => [
        'bin' => Env::get('PYTHON_BIN', ''),
        'project_root' => Env::get('PYTHON_PROJECT_ROOT', $base),
        'time_budget_s' => Env::getInt('PYTHON_TIME_BUDGET_S', 30),
        'wall_deadline_s' => Env::getInt('PYTHON_WALL_DEADLINE_S', 60),
        'health_timeout_s' => Env::getInt('PYTHON_HEALTH_TIMEOUT_S', 15),
    ],
    'limits' => [
        'max_upload_bytes' => Env::getInt('MAX_UPLOAD_BYTES', 10 * 1024 * 1024),
        'max_rows' => Env::getInt('MAX_ROWS', 20000),
        'max_groups' => Env::getInt('MAX_GROUPS', 20),
        'max_pieces' => Env::getInt('MAX_PIECES', 20000),
    ],
    'device' => [
        // Local/test can explicitly keep the existing browser client usable
        // without a token. Production defaults to required authentication.
        'required' => Env::getBool(
            'DEVICE_AUTH_REQUIRED',
            !in_array(Env::get('APP_ENV', 'production'), ['local', 'testing'], true)
        ),
        // Pairing still requires a server-operator-issued, single-use code.
        // It is never a public self-enrollment endpoint.
        'pairing_enabled' => Env::getBool('DEVICE_PAIRING_ENABLED', true),
        'pairing_ttl_seconds' => Env::getInt('DEVICE_PAIRING_TTL_SECONDS', 900),
        'token_ttl_seconds' => Env::getInt('DEVICE_TOKEN_TTL_SECONDS', 2_592_000),
        'pairing_rate_limit' => Env::getInt('DEVICE_PAIRING_RATE_LIMIT', 5),
        'pairing_rate_window_seconds' => Env::getInt('DEVICE_PAIRING_RATE_WINDOW_SECONDS', 900),
    ],
    'defaults' => [
        'kerf_mm' => Env::getInt('DEFAULT_KERF_MM', 5),
        'trim_mm' => Env::getInt('DEFAULT_TRIM_MM', 20),
        'min_reusable_offcut_mm' => Env::getInt('DEFAULT_MIN_OFFCUT_MM', 1000),
    ],
    'allowlists' => [
        'diameters_mm' => [6, 8, 10, 12, 14, 16, 20, 24, 25, 28, 32, 36, 40],
        'grades' => ['B400BWR', 'B500BWR', 'B500B', 'Grade 60'],
    ],
];
