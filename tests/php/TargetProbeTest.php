<?php

declare(strict_types=1);

use Tests\Assert;

$source = static function (string $path): string {
    Assert::true(is_file($path), 'probe file is missing: ' . $path);

    return (string) file_get_contents($path);
};

return [
    'the canonical probe consumes the versioned target configuration' => static function () use ($source): void {
        $code = $source(__DIR__ . '/../../tools/target_check.php');

        Assert::contains('use App\\Support\\TargetRequirements;', $code);
        Assert::contains("require __DIR__ . '/../config/laravel.php';", $code);
        Assert::contains('TargetRequirements::evaluate(', $code);
        Assert::contains("\$target['framework'] . ' ' . \$target['version']", $code);
    },

    'the Laravel 13 probe delegates to the canonical probe' => static function () use ($source): void {
        $code = $source(__DIR__ . '/../../tools/laravel13_check.php');

        Assert::contains("require __DIR__ . '/target_check.php';", $code);
    },
];
