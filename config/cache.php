<?php

declare(strict_types=1);

use Illuminate\Support\Str;

return [
    // File and array stores keep the default deployment free of Redis/services.
    'default' => env('CACHE_STORE', 'file'),

    'stores' => [
        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],
        'file' => [
            'driver' => 'file',
            'path' => storage_path('framework/cache/data'),
            'lock_path' => storage_path('framework/cache/locks'),
        ],
    ],

    'prefix' => env('CACHE_PREFIX', Str::slug((string) env('APP_NAME', 'Axumatic RebarCut')) . '-cache-'),
    'serializable_classes' => false,
];
