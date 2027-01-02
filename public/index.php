<?php

/**
 * Public entry point for the Laravel application.
 *
 * The previous dependency-free implementation is retained at legacy/index.php
 * for an explicit, audited rollback. It is outside public/ so it is not a
 * second web-accessible front controller.
 */

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap/autoload.php';

// Let PHP's built-in server serve real public files itself.
if (PHP_SAPI === 'cli-server') {
    $requested = __DIR__ . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if (is_file($requested)) {
        return false;
    }
}

\App\Support\Env::load(APP_BASE_PATH . '/.env');

// Rollback is an operator decision, not a request parameter. Never allow a
// query string or header to select the old authentication implementation.
if (\App\Support\Env::getBool('LEGACY_FRONT_CONTROLLER', false)) {
    require APP_BASE_PATH . '/legacy/index.php';
    return;
}

\App\Support\LaravelFrontController::dispatch();
