<?php

/**
 * Front controller. Single entry point for every request in local development
 * and on Apache/cPanel (document root points at public/).
 */

declare(strict_types=1);

use App\Auth\AuthException;
use App\Auth\AuthenticatedUser;
use App\Auth\Authentication;
use App\Auth\ClerkJwtVerifier;
use App\Auth\PdoUserRepository;
use App\Http\ApiResponse;
use App\Http\Health;
use App\Http\Html;
use App\Http\Json;
use App\Http\Request;
use App\Http\RouteMatch;
use App\Http\Router;
use App\Http\SchedulesApi;
use App\Import\PythonBbsReader;
use App\Import\RowValidator;
use App\Job\JobBuilder;
use App\Job\OptimisationService;
use App\Job\PlanCsv;
use App\Job\ResultValidator;
use App\Pdf\CuttingPlanPdf;
use App\Spreadsheet\CuttingPlanWorkbook;
use App\Process\ProcessException;
use App\Process\PythonRunner;
use App\Storage\FileStore;
use App\Support\Config;
use App\Support\Database;
use App\Support\Env;

if (!defined('APP_BASE_PATH')) {
    require dirname(__DIR__) . '/bootstrap/autoload.php';
}
require_once APP_BASE_PATH . '/bootstrap/autoload.php';

// PHP's built-in server (scripts/serve.ps1) sends everything here; let it serve
// real files (css, js, images) itself.
if (PHP_SAPI === 'cli-server') {
    $requested = APP_BASE_PATH . '/public' . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (is_file($requested)) {
        return false;
    }
}

Env::load(APP_BASE_PATH . '/.env');

$config = Config::load(APP_BASE_PATH . '/config/app.php');
date_default_timezone_set($config->getString('app.timezone', 'UTC'));

$debug = $config->getBool('app.debug');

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

// Authentication is composed here, at the edge of the application. The rest
// of the code depends on TokenVerifier/UserRepository abstractions, so a future
// PHP identity provider can replace Clerk without changing ownership or data.
$authenticate = static function () use ($config): AuthenticatedUser {
    try {
        $provider = $config->getString('auth.provider', 'clerk');
        if ($provider !== 'clerk') {
            throw new AuthException('E1102', 'No authentication provider is configured for this installation.');
        }
        $issuer = $config->getString('auth.clerk_issuer');
        $jwksUrl = $config->getString('auth.clerk_jwks_url');
        if ($issuer === '' || $jwksUrl === '') {
            throw new AuthException('E1102', 'Set CLERK_ISSUER or CLERK_DOMAIN before using protected APIs.');
        }
        $verifier = new ClerkJwtVerifier(
            $issuer,
            $jwksUrl,
            $config->getString('auth.clerk_audience') !== '' ? $config->getString('auth.clerk_audience') : null,
            null,
            $config->getInt('auth.clock_skew_s', 60),
        );
        // Lazy: a missing or invalid token must not require a DB connection.
        $users = static fn () => new PdoUserRepository(Database::pdo($config));
        $authorization = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? null;
        return (new Authentication($verifier, $users, $provider))->authenticate($authorization);
    } catch (AuthException $error) {
        throw $error;
    } catch (Throwable) {
        throw new AuthException('E1102', 'Authentication is temporarily unavailable.');
    }
};

/** Run a handler only after PHP has verified the request and loaded its user. */
$protect = static function (callable $handler) use ($authenticate): callable {
    return static function (array $params) use ($handler, $authenticate): array {
        try {
            $user = $authenticate();
        } catch (AuthException $error) {
            return ApiResponse::refuse($error->errorCode, $error->detail);
        }
        return $handler($user, $params);
    };
};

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

$router->get('/api/auth/me', $protect(static function (AuthenticatedUser $user, array $params): array {
    return ApiResponse::guard(static fn (): array => ['user' => $user->toArray()]);
}));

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
            '/api/auth/me',
            '/api/uploads',
            '/api/uploads/{id}/preview',
            '/api/optimisations',
            '/api/optimisations/{id}',
        ],
    ]);
});

// The workspace API. One closure builds the request-scoped objects; every
// handler is wrapped by ApiResponse so error codes are decided in one place.
$schedulesApi = static function (AuthenticatedUser $user) use ($config): SchedulesApi {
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
        null,
        $user->id,
    );
};

$router->post('/api/uploads', $protect(static function (AuthenticatedUser $user, array $params) use ($schedulesApi): array {
    if (!Request::sameOrigin($_SERVER['HTTP_ORIGIN'] ?? null, $_SERVER['HTTP_HOST'] ?? null)) {
        return ApiResponse::refuse('E2008', 'Cross-site upload refused.');
    }
    return ApiResponse::guard(
        static fn (): array => $schedulesApi($user)->upload($_FILES['file'] ?? null),
        201
    );
}));

$router->get('/api/uploads', $protect(static function (AuthenticatedUser $user, array $params) use ($schedulesApi): array {
    return ApiResponse::guard(static fn (): array => $schedulesApi($user)->uploads());
}));

$router->post('/api/uploads/{id}/preview', $protect(static function (AuthenticatedUser $user, array $params) use ($schedulesApi): array {
    return ApiResponse::guard(static function () use ($schedulesApi, $user, $params): array {
        $body = Request::jsonBody();
        return $schedulesApi($user)->preview((string) $params['id'], $body);
    });
}));

$router->post('/api/optimisations', $protect(static function (AuthenticatedUser $user, array $params) use ($schedulesApi): array {
    return ApiResponse::guard(static function () use ($schedulesApi, $user): array {
        $body = Request::jsonBody();
        return $schedulesApi($user)->optimise($body);
    }, 201);
}));

$router->get('/api/optimisations', $protect(static function (AuthenticatedUser $user, array $params) use ($schedulesApi): array {
    return ApiResponse::guard(static function () use ($schedulesApi, $user): array {
        $uploadId = $_GET['upload_id'] ?? null;
        return $schedulesApi($user)->plans(is_string($uploadId) && $uploadId !== '' ? $uploadId : null);
    });
}));

$router->get('/api/optimisations/{id}', $protect(static function (AuthenticatedUser $user, array $params) use ($schedulesApi): array {
    return ApiResponse::guard(static fn (): array => $schedulesApi($user)->plan((string) $params['id']));
}));

$publicDir = APP_BASE_PATH . '/public';
$router->get('/api/optimisations/{id}/export.xlsx', $protect(static function (AuthenticatedUser $user, array $params) use ($schedulesApi): array {
    return ApiResponse::guardDownload(static function () use ($schedulesApi, $user, $params): array {
        $plan = $schedulesApi($user)->plan((string) $params['id'])['plan'];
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
}));

$router->get('/api/optimisations/{id}/export.pdf', $protect(static function (AuthenticatedUser $user, array $params) use ($schedulesApi): array {
    return ApiResponse::guardDownload(static function () use ($schedulesApi, $user, $params): array {
        $plan = $schedulesApi($user)->plan((string) $params['id'])['plan'];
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
}));

$router->get('/api/optimisations/{id}/export.csv', $protect(static function (AuthenticatedUser $user, array $params) use ($schedulesApi): array {
    return ApiResponse::guardDownload(static function () use ($schedulesApi, $user, $params): array {
        $plan = $schedulesApi($user)->plan((string) $params['id'])['plan'];
        return [
            'status' => 200,
            'headers' => [
                'content-type' => 'text/csv; charset=utf-8',
                'content-disposition' => 'attachment; filename="cutting-plan-' . $plan['id'] . '.csv"',
                'cache-control' => 'no-store',
            ],
            'body' => PlanCsv::render($plan),
        ];
    });
}));

$router->get('/', static fn (): array => Html::spa($publicDir));
$router->get('/app', static fn (): array => Html::spa($publicDir));
$router->get('/app/{section}', static fn (): array => Html::spa($publicDir));
foreach (['/sign-in', '/sign-up', '/account'] as $authPath) {
    $router->get($authPath, static fn (): array => Html::spa($publicDir));
    $router->get($authPath . '/{section}', static fn (): array => Html::spa($publicDir));
}

$match = $router->resolve($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');

// Clerk's path-based components can use several nested segments (for example
// /account/security/password). Serve only those auth namespaces as SPA deep
// links; an unknown /api path must remain a JSON 404, not HTML.
if ($match === null && strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (is_string($requestPath) && preg_match('#^/(?:sign-in|sign-up|account)(?:/|$)#', $requestPath) === 1) {
        $match = new RouteMatch(static fn (): array => Html::spa($publicDir));
    }
}

if ($match === null) {
    $response = Json::error('E9000', 'Not found.', ['path' => $_SERVER['REQUEST_URI'] ?? '/']);
    $response['status'] = 404;
} elseif ($match->methodNotAllowed()) {
    $response = Json::error('E9000', 'Method not allowed.', ['method' => $_SERVER['REQUEST_METHOD'] ?? '']);
    $response['status'] = 405;
} else {
    /** @var callable $handler */
    $handler = $match->handler;
    $response = $handler($match->params);
}

http_response_code($response['status']);
foreach ($response['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
echo $response['body'];
