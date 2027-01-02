<?php

/**
 * Front controller. Single entry point for every request in local development
 * and on Apache/cPanel (document root points at public/).
 */

declare(strict_types=1);

use App\Http\ApiResponse;
use App\Http\DeviceApi;
use App\Http\DeviceAuth;
use App\Http\DeviceRateLimiter;
use App\Http\Health;
use App\Http\Html;
use App\Http\Json;
use App\Http\Request;
use App\Http\Router;
use App\Http\SchedulesApi;
use App\Import\ImportException;
use App\Import\PythonBbsReader;
use App\Import\RowValidator;
use App\Job\JobBuilder;
use App\Job\OptimisationService;
use App\Job\ResultValidator;
use App\Pdf\CuttingPlanPdf;
use App\Spreadsheet\CuttingPlanWorkbook;
use App\Process\ProcessException;
use App\Process\PythonRunner;
use App\Storage\DeviceTokenStore;
use App\Storage\FileStore;
use App\Support\Config;
use App\Support\Database;
use App\Support\Env;

require_once __DIR__ . '/../bootstrap/autoload.php';

// PHP's built-in server (scripts/serve.ps1) sends everything here; let it serve
// real files (css, js, images) itself.
if (PHP_SAPI === 'cli-server') {
    $requested = __DIR__ . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (is_file($requested)) {
        return false;
    }
}

Env::load(APP_BASE_PATH . '/.env');

$config = Config::load(APP_BASE_PATH . '/config/app.php');
date_default_timezone_set($config->getString('app.timezone', 'UTC'));

$debug = $config->getBool('app.debug');

$deviceStore = new DeviceTokenStore($config->getString('paths.storage', APP_BASE_PATH . '/storage'));
$deviceAuth = new DeviceAuth($deviceStore, $config->getBool('device.required'));
$deviceApi = new DeviceApi(
    $deviceStore,
    $deviceAuth,
    $config->getBool('device.pairing_enabled'),
    $config->getInt('device.pairing_ttl_seconds', 900),
    $config->getInt('device.token_ttl_seconds', 2_592_000),
    new DeviceRateLimiter($config->getString('paths.storage', APP_BASE_PATH . '/storage')),
    $config->getInt('device.pairing_rate_limit', 5),
    $config->getInt('device.pairing_rate_window_seconds', 900),
);

// Android uses Authorization; the React client uses an HttpOnly device cookie
// after browser pairing. Never accept an array-shaped cookie/header value.
$deviceCredential = static function (): ?string {
    if (array_key_exists('HTTP_AUTHORIZATION', $_SERVER)) {
        $authorization = $_SERVER['HTTP_AUTHORIZATION'];
        return is_string($authorization) ? $authorization : null;
    }
    $cookie = $_COOKIE['axm_device'] ?? null;
    return is_string($cookie) && $cookie !== '' ? 'Bearer ' . $cookie : null;
};

// Nothing leaks to the browser: exceptions become a catalogued error with a
// correlation id; details go to the log only.
set_exception_handler(static function (Throwable $e) use ($config, $debug): void {
    $id = Json::correlationId();
    error_log(sprintf('[%s] %s: %s in %s:%d', $id, $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
    $response = Json::error('E9000', null, [], $id);
    if ($config->isLocal() || $debug) {
        $decoded = json_decode($response['body'], true) ?: [];
        $decoded['error']['debug'] = ['class' => $e::class, 'message' => $e->getMessage()];
        $response['body'] = (string) json_encode($decoded, JSON_UNESCAPED_SLASHES);
    }
    http_response_code($response['status']);
    foreach ($response['headers'] as $name => $value) {
        header($name . ': ' . $value);
    }
    echo $response['body'];
});

$router = new Router();

$router->get('/api/health', static function () use ($config): array {
    $snapshot = Health::snapshot(
        $config,
        static function () use ($config): array {
            // Without proc_open we can only report that a file exists, and we
            // say so rather than implying the engine was tested.
            if (!function_exists('proc_open')) {
                return Health::pythonExists($config->getString('python.bin'));
            }
            $runner = PythonRunner::fromConfig($config);
            try {
                $result = $runner->run(
                    [$runner->scriptPath(['optimizer', 'health_probe.py'])],
                    (float) $config->getInt('python.health_timeout_s', 15),
                );
            } catch (ProcessException $e) {
                return ['ok' => false, 'executed' => false, 'detail' => $e->getMessage()];
            }
            return Health::parseProbe($result, $config->getString('python.bin'));
        },
        static fn (): array => Database::ping($config),
    );
    return Json::raw($snapshot, $snapshot['status'] === 'ok' ? 200 : 503);
});

$router->get('/api/error-catalog', static function (): array {
    $catalog = [];
    foreach (\App\Support\ErrorCatalog::codes() as $code) {
        $catalog[$code] = [
            'status' => \App\Support\ErrorCatalog::httpStatus($code),
            'message' => \App\Support\ErrorCatalog::message($code),
        ];
    }
    return Json::success($catalog);
});

// Device pairing is not account enrollment. The only way to obtain a code is
// the server-operator CLI; the public endpoint can consume that code once.
// Android receives a bearer token in JSON. A browser pairing request instead
// receives an HttpOnly cookie and never receives the raw token in JavaScript.
$router->post('/api/device/pair', static function () use ($deviceApi, $config): array {
    $browserToken = null;
    $response = ApiResponse::guard(static function () use ($deviceApi, &$browserToken): array {
        $body = Request::jsonBody();
        $clientKey = hash('sha256', implode('|', [
            (string) ($_SERVER['REMOTE_ADDR'] ?? 'local'),
            (string) ($body['device_id'] ?? ''),
        ]));
        $result = $deviceApi->pair($body, $clientKey);
        if (($body['browser'] ?? false) === true) {
            $browserToken = $result['token'];
            unset($result['token'], $result['token_id']);
        }
        return $result;
    }, 201);

    if ($browserToken !== null) {
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || str_starts_with($config->getString('app.url'), 'https://');
        $response['headers']['Set-Cookie'] = 'axm_device=' . rawurlencode($browserToken)
            . '; Path=/api; HttpOnly; SameSite=Strict; Max-Age='
            . max(1, $config->getInt('device.token_ttl_seconds', 2_592_000))
            . ($secure ? '; Secure' : '');
    }
    return $response;
});

$router->post('/api/device/revoke', static function () use ($deviceApi, $deviceCredential): array {
    return ApiResponse::guard(static fn (): array => $deviceApi->revoke($deviceCredential()));
});

$router->get('/api/device', static function () use ($config, $deviceAuth, $deviceCredential): array {
    $credential = $deviceCredential();
    $authenticated = false;
    try {
        $authenticated = $deviceAuth->authorize($credential) !== null;
    } catch (ImportException) {
        // Status is a boolean probe, not an authentication error response.
    }
    return Json::success([
        'pairing_enabled' => $config->getBool('device.pairing_enabled'),
        'authentication_required' => $config->getBool('device.required'),
        'authenticated' => $authenticated,
        'credential_present' => $credential !== null && $credential !== '',
        'token_ttl_seconds' => $config->getInt('device.token_ttl_seconds', 2_592_000),
    ]);
});

// The API index moved off `/` when the interface landed: `/` is the product
// page, `/api` lists the machine-readable endpoints, and the workspace lives at
// `/app` — all four served by the same built bundle below.
$router->get('/api', static function (): array {
    return Json::raw([
        'status' => 'ok',
        'message' => 'Axumatic RebarCut API. The interface is at /.',
        'endpoints' => [
            '/api/health',
            '/api/error-catalog',
            '/api/device/pair',
            '/api/device/revoke',
            '/api/device',
            '/api/uploads',
            '/api/uploads/{id}/preview',
            '/api/optimisations',
            '/api/optimisations/{id}',
            '/api/optimisations/{id}/export.xlsx',
            '/api/optimisations/{id}/export.pdf',
        ],
    ]);
});

// The workspace API. One closure builds the request-scoped objects; every
// handler is wrapped by ApiResponse so error codes are decided in one place.
$schedulesApi = static function () use ($config): SchedulesApi {
    $runner = PythonRunner::fromConfig($config);
    $service = new OptimisationService(
        new PythonBbsReader($runner, (float) $config->getInt('python.wall_deadline_s', 60)),
        $runner,
        RowValidator::fromConfig($config),
        new JobBuilder($config->getInt('limits.max_groups', 20), $config->getInt('limits.max_pieces', 20000)),
        new ResultValidator(),
        $config->getString('paths.jobs', APP_BASE_PATH . '/storage/jobs'),
        (float) $config->getInt('python.time_budget_s', 30),
        (float) $config->getInt('python.wall_deadline_s', 60),
        $config->getInt('defaults.kerf_mm', 5),
        $config->getInt('defaults.trim_mm', 20),
        $config->getInt('defaults.min_reusable_offcut_mm', 1000),
    );

    return new SchedulesApi(
        new FileStore($config->getString('paths.storage', APP_BASE_PATH . '/storage')),
        new PythonBbsReader($runner, (float) $config->getInt('python.wall_deadline_s', 60)),
        $service,
        RowValidator::fromConfig($config),
        $config->getInt('limits.max_upload_bytes', 10_485_760),
    );
};

$router->post('/api/uploads', static function () use ($schedulesApi): array {
    if (!Request::sameOrigin($_SERVER['HTTP_ORIGIN'] ?? null, $_SERVER['HTTP_HOST'] ?? null)) {
        return ApiResponse::refuse('E2008', 'Cross-site upload refused.');
    }
    return ApiResponse::guard(
        static fn (): array => $schedulesApi()->upload($_FILES['file'] ?? null),
        201
    );
});

$router->get('/api/uploads', static function () use ($schedulesApi): array {
    return ApiResponse::guard(static fn (): array => $schedulesApi()->uploads());
});

$router->post('/api/uploads/{id}/preview', static function (array $params) use ($schedulesApi): array {
    return ApiResponse::guard(static function () use ($schedulesApi, $params): array {
        $body = Request::jsonBody();
        return $schedulesApi()->preview((string) $params['id'], $body);
    });
});

$router->post('/api/optimisations', static function () use ($schedulesApi): array {
    return ApiResponse::guard(static function () use ($schedulesApi): array {
        $body = Request::jsonBody();
        return $schedulesApi()->optimise($body);
    }, 201);
});

$router->get('/api/optimisations', static function () use ($schedulesApi): array {
    return ApiResponse::guard(static function () use ($schedulesApi): array {
        $uploadId = $_GET['upload_id'] ?? null;
        return $schedulesApi()->plans(is_string($uploadId) && $uploadId !== '' ? $uploadId : null);
    });
});

$router->get('/api/optimisations/{id}', static function (array $params) use ($schedulesApi): array {
    return ApiResponse::guard(static fn (): array => $schedulesApi()->plan((string) $params['id']));
});

$router->put('/api/optimisations/{id}', static function (array $params) use ($schedulesApi): array {
    return ApiResponse::guard(static function () use ($schedulesApi, $params): array {
        return $schedulesApi()->update((string) $params['id'], Request::jsonBody());
    });
});

$publicDir = APP_BASE_PATH . '/public';
$router->get('/api/optimisations/{id}/export.xlsx', static function (array $params) use ($schedulesApi): array {
    return ApiResponse::guardDownload(static function () use ($schedulesApi, $params): array {
        $plan = $schedulesApi()->plan((string) $params['id'])['plan'];
        return [
            'status' => 200,
            'headers' => [
                'content-type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'content-disposition' => 'attachment; filename="cutting-plan-' . $plan['id'] . '.xlsx"',
                'cache-control' => 'no-store',
            ],
            'body' => CuttingPlanWorkbook::build($plan),
        ];
    });
});

$router->get('/api/optimisations/{id}/export.pdf', static function (array $params) use ($schedulesApi): array {
    return ApiResponse::guardDownload(static function () use ($schedulesApi, $params): array {
        $plan = $schedulesApi()->plan((string) $params['id'])['plan'];
        return [
            'status' => 200,
            'headers' => [
                'content-type' => 'application/pdf',
                'content-disposition' => 'attachment; filename="cutting-plan-' . $plan['id'] . '.pdf"',
                'cache-control' => 'no-store',
            ],
            'body' => CuttingPlanPdf::build($plan),
        ];
    });
});

$router->get('/', static fn (): array => Html::spa($publicDir));
$router->get('/app', static fn (): array => Html::spa($publicDir));
$router->get('/app/{section}', static fn (): array => Html::spa($publicDir));
$router->get('/app/{section}/{id}', static fn (): array => Html::spa($publicDir));
$router->get('/app/{section}/{id}/{action}', static fn (): array => Html::spa($publicDir));

$match = $router->resolve($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');

if ($match === null) {
    $response = Json::error('E9000', 'Not found.', ['path' => $_SERVER['REQUEST_URI'] ?? '/']);
    $response['status'] = 404;
} elseif ($match->methodNotAllowed()) {
    $response = Json::error('E9000', 'Method not allowed.', ['method' => $_SERVER['REQUEST_METHOD'] ?? '']);
    $response['status'] = 405;
} else {
    $response = null;
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    try {
        if (is_string($path) && $deviceAuth->protects($path)) {
            // In production this is an authorization boundary for uploads,
            // plans, edits and both export formats. Local/test compatibility
            // mode still verifies any credential that is supplied.
            $deviceAuth->authorize($deviceCredential());
        }
    } catch (ImportException $error) {
        $details = $error->detail !== '' ? ['detail' => $error->detail] : [];
        if ($error->context !== []) {
            $details['context'] = $error->context;
        }
        $response = Json::error($error->errorCode, null, $details);
    }

    if ($response === null) {
        /** @var callable $handler */
        $handler = $match->handler;
        $response = $handler($match->params);
    }
}

http_response_code($response['status']);
foreach ($response['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
echo $response['body'];
