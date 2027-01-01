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

$clerkDomain = trim((string) Env::get('CLERK_DOMAIN', ''));
$clerkIssuer = rtrim(trim((string) Env::get('CLERK_ISSUER', '')), '/');
if ($clerkIssuer === '' && $clerkDomain !== '') {
    $clerkIssuer = 'https://' . $clerkDomain;
}
$clerkJwksUrl = (string) Env::get(
    'CLERK_JWKS_URL',
    $clerkIssuer !== '' ? $clerkIssuer . '/.well-known/jwks.json' : '',
);

// The same file is read by the dependency-free legacy front controller and by
// Laravel. Use Laravel's env() when available, with the legacy reader as a
// fallback; this keeps APP_KEY and the other new keys visible in both modes.
$laravelEnv = static function (string $key, mixed $default = null): mixed {
    if (function_exists('env')) {
        return env($key, $default);
    }
    if (is_bool($default)) {
        return Env::getBool($key, $default);
    }
    if (is_int($default)) {
        return Env::getInt($key, $default);
    }

    return Env::get($key, is_string($default) || $default === null ? $default : null);
};

return [
    // Laravel 13 configuration keys. The legacy nested "app" key is retained
    // below so the existing custom PHP front controller keeps working.
    'name' => $laravelEnv('APP_NAME', 'Axumatic RebarCut'),
    'env' => $laravelEnv('APP_ENV', 'production'),
    'debug' => $laravelEnv('APP_DEBUG', false),
    'url' => $laravelEnv('APP_URL', 'http://127.0.0.1:8080'),
    'timezone' => $laravelEnv('APP_TIMEZONE', 'UTC'),
    'locale' => $laravelEnv('APP_LOCALE', 'en'),
    'fallback_locale' => $laravelEnv('APP_FALLBACK_LOCALE', 'en'),
    'faker_locale' => $laravelEnv('APP_FAKER_LOCALE', 'en_US'),
    'cipher' => 'AES-256-CBC',
    'key' => $laravelEnv('APP_KEY', ''),
    'previous_keys' => array_filter(explode(',', (string) $laravelEnv('APP_PREVIOUS_KEYS', ''))),
    'maintenance' => [
        'driver' => $laravelEnv('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => $laravelEnv('APP_MAINTENANCE_STORE', 'file'),
    ],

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
    'auth' => [
        // The composition root selects the TokenVerifier implementation. The
        // rest of the application only knows Authentication and UserRepository.
        'provider' => Env::get('AUTH_PROVIDER', 'clerk'),
        'clerk_issuer' => $clerkIssuer,
        'clerk_jwks_url' => $clerkJwksUrl,
        'clerk_audience' => Env::get('CLERK_AUDIENCE', ''),
        'clock_skew_s' => Env::getInt('AUTH_CLOCK_SKEW_S', 60),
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
