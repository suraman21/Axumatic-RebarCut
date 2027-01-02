<?php

/**
 * Front-controller device credential regression.
 *
 * Run from the repository root with native PHP, or through PHP-WASM:
 *   php tests/e2e/device_credentials.php
 *
 * This boots the real public/index.php for each simulated HTTP request. It uses
 * an isolated temporary storage directory and never writes to the workspace.
 */

declare(strict_types=1);

use App\Storage\DeviceTokenStore;

$base = dirname(__DIR__, 2);
$storage = sys_get_temp_dir() . '/axm-device-http-' . bin2hex(random_bytes(4));
if (!mkdir($storage, 0o770, true) && !is_dir($storage)) {
    throw new RuntimeException('could not create test storage');
}
register_shutdown_function(static function () use ($storage): void {
    if (!is_dir($storage)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($storage, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($storage);
});

// Set these before every front-controller boot. Env::load() does not replace
// an existing environment value, so a developer's .env cannot change the test.
putenv('APP_ENV=production');
putenv('APP_DEBUG=0');
putenv('STORAGE_PATH=' . $storage);
require $base . '/bootstrap/autoload.php';
$store = new DeviceTokenStore($storage);
$device = 'browser_device_1234567890';
$pairing = $store->createPairing($device, 'HTTP regression');
$issued = $store->pair($pairing['code'], $device, 'HTTP regression');
$token = $issued['token'];

/**
 * @return array{status:int,body:string}
 */
function device_http_request(
    string $base,
    string $method,
    string $uri,
    ?string $cookie = null,
    ?string $authorization = null,
): array {
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REQUEST_URI'] = $uri;
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['HTTP_HOST'] = 'rebar.example';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTPS']);
    if ($authorization !== null) {
        $_SERVER['HTTP_AUTHORIZATION'] = $authorization;
    }
    $_COOKIE = $cookie === null ? [] : ['axm_device' => $cookie];
    $_GET = [];
    $_POST = [];
    $_FILES = [];
    http_response_code(200);

    ob_start();
    try {
        require $base . '/public/index.php';
        $body = (string) ob_get_clean();
    } catch (Throwable $error) {
        ob_end_clean();
        throw $error;
    }
    return ['status' => http_response_code(), 'body' => $body];
}

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$errorCode = static fn (array $response): string =>
    (string) (json_decode($response['body'], true)['error']['code'] ?? '');

$response = device_http_request($base, 'GET', '/api/optimisations');
$check(
    $response['status'] === 401 && $errorCode($response) === 'E4101',
    'production request without a credential was not E4101',
);

// The browser sends the raw token only in the HttpOnly cookie. The front
// controller must turn that cookie into the same Bearer credential Android
// sends explicitly; otherwise every browser saved-project request is denied.
$response = device_http_request($base, 'GET', '/api/optimisations', $token);
$check($response['status'] === 200, 'valid axm_device cookie did not authenticate: ' . $response['body']);

// An explicitly supplied Authorization header is never silently replaced by a
// cookie. This also prevents a stale browser cookie from masking a bad mobile
// credential.
$response = device_http_request($base, 'GET', '/api/optimisations', 'invalid', 'Bearer ' . $token);
$check($response['status'] === 200, 'Authorization header did not take precedence over the cookie');
$response = device_http_request($base, 'GET', '/api/optimisations', $token, 'Bearer invalid');
$check(
    $response['status'] === 401 && $errorCode($response) === 'E4102',
    'invalid Authorization header was replaced by a valid cookie',
);
$response = device_http_request($base, 'GET', '/api/optimisations', 'invalid');
$check(
    $response['status'] === 401 && $errorCode($response) === 'E4102',
    'invalid cookie was not rejected',
);

$response = device_http_request($base, 'GET', '/api/device', $token);
$check(
    $response['status'] === 200
        && (json_decode($response['body'], true)['data']['authenticated'] ?? false) === true,
    'device status did not authenticate the cookie',
);

// Revocation uses the same credential boundary as the other device endpoints.
$response = device_http_request($base, 'POST', '/api/device/revoke', $token);
$check($response['status'] === 200, 'cookie could not revoke its own token: ' . $response['body']);
$response = device_http_request($base, 'GET', '/api/optimisations', $token);
$check(
    $response['status'] === 401 && $errorCode($response) === 'E4102',
    'revoked cookie still authenticated',
);

echo "device HTTP credential regression: PASS ($checks checks)\n";
