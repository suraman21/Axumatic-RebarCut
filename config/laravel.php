<?php

declare(strict_types=1);

/**
 * Versioned target framework requirements used by tools/target_check.php.
 *
 * Change the target version and its runtime requirements here when planning a
 * future upgrade. The probe and TargetRequirements evaluator are version-neutral;
 * the former framework-specific probe remains a compatibility entry point. Package
 * version constraints belong in composer.json and the committed composer.lock file,
 * not in this runtime probe.
 *
 * The PHP value is a minimum, not an exact version pin. The selected test
 * environment may use PHP 8.2 or a later compatible version when its full
 * target probe passes; the probe records the actual runtime. Composer remains
 * responsible for the stable package versions in composer.lock.
 */
return [
    'framework' => 'Laravel',
    'version' => '12',
    'minimum_php_version_id' => 80200,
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
