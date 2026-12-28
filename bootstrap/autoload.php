<?php

/**
 * Minimal PSR-4 autoloader for the App\ namespace.
 *
 * Deliberately not Composer's: the app must boot on a machine where
 * `composer install` has not run yet, so setup problems are reported by our
 * own health endpoint instead of a fatal "vendor/autoload.php missing".
 * Composer is still used for third-party libraries (PhpSpreadsheet, Dompdf,
 * PHPUnit) and its autoloader is loaded when present.
 */

declare(strict_types=1);

const APP_BASE_PATH = __DIR__ . '/..';

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = APP_BASE_PATH . '/app/' . $relative . '.php';
    if (is_file($file)) {
        require $file;
    }
});

$composerAutoload = APP_BASE_PATH . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require $composerAutoload;
}
