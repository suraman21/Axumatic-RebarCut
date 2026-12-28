<?php

/**
 * Front controller. Single entry point for every request in local development
 * and on Apache/cPanel (document root points at public/).
 */

declare(strict_types=1);

use App\Http\Health;
use App\Http\Html;
use App\Http\Json;
use App\Http\Router;
use App\Process\ProcessException;
use App\Process\PythonRunner;
use App\Support\Config;
use App\Support\Database;
use App\Support\Env;

require __DIR__ . '/../bootstrap/autoload.php';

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

// The API index moved off `/` when the interface landed: `/` is the product
// page, `/api` lists the machine-readable endpoints, and the workspace lives at
// `/app` — all four served by the same built bundle below.
$router->get('/api', static function (): array {
    return Json::raw([
        'status' => 'ok',
        'message' => 'Axumatic RebarCut API. The interface is at /.',
        'endpoints' => ['/api/health', '/api/error-catalog'],
    ]);
});

$publicDir = APP_BASE_PATH . '/public';
$router->get('/', static fn (): array => Html::spa($publicDir));
$router->get('/app', static fn (): array => Html::spa($publicDir));
$router->get('/app/{section}', static fn (): array => Html::spa($publicDir));

$match = $router->resolve($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');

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
