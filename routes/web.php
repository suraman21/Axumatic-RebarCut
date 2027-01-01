<?php

// Inactive Laravel scaffold: the legacy front controller owns these SPA paths
// until the P7-09 route migration preserves every existing API route.

declare(strict_types=1);

use App\Http\Html;
use Illuminate\Support\Facades\Route;

$spa = static function () {
    $result = Html::spa(public_path());

    return response($result['body'], $result['status'], $result['headers']);
};

Route::get('/', $spa);
foreach (['app', 'sign-in', 'sign-up', 'account'] as $prefix) {
    Route::get('/' . $prefix . '/{section?}', $spa)->where('section', '.*');
}
