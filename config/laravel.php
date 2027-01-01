<?php

declare(strict_types=1);

/**
 * Target framework requirements used by tools/laravel13_check.php.
 *
 * Change the target version and its runtime requirements here when planning a
 * future upgrade. Package version constraints belong in composer.json and the
 * committed composer.lock file, not in this runtime probe.
 */
return [
    'framework' => 'Laravel',
    'version' => '13',
    'minimum_php_version_id' => 80300,
    'required_extensions' => [
        'ctype',
        'curl',
        'dom',
        'fileinfo',
        'filter',
        'gd',
        'hash',
        'mbstring',
        'openssl',
        'pdo',
        'pdo_mysql',
        'session',
        'tokenizer',
        'xml',
        'zip',
    ],
];
