<?php

declare(strict_types=1);

namespace App\Support;

/** Boot Laravel for application, authentication, OAuth and project requests. */
final class LaravelFrontController
{
    public static function dispatch(): void
    {
        $laravel = require APP_BASE_PATH.'/bootstrap/app.php';
        $laravel->handleRequest(\Illuminate\Http\Request::capture());
    }
}
