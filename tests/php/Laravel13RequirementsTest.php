<?php

declare(strict_types=1);

use App\Support\Laravel13Requirements;
use Tests\Assert;

$target = require dirname(__DIR__, 2) . '/config/laravel.php';
$allExtensions = $target['required_extensions'];
$minimum = $target['minimum_php_version_id'];

return [
    'the PHP floor comes from the versioned target configuration' => static function () use ($target, $allExtensions, $minimum): void {
        $oldPhp = Laravel13Requirements::evaluate($minimum - 100, $allExtensions, true, $target);
        Assert::false($oldPhp['ok']);
        Assert::same('FAIL', $oldPhp['checks'][0]['status']);
        Assert::true(Laravel13Requirements::evaluate($minimum, $allExtensions, true, $target)['ok']);
        Assert::true(Laravel13Requirements::evaluate($minimum + 100, $allExtensions, true, $target)['ok']);
    },

    'PHP 8.4 and 8.5 satisfy the configured minimum' => static function () use ($target, $allExtensions): void {
        foreach ([80400, 80500] as $versionId) {
            $result = Laravel13Requirements::evaluate($versionId, $allExtensions, true, $target);
            Assert::true($result['ok']);
            Assert::same('PASS', $result['checks'][0]['status']);
        }
    },

    'loaded extension names are matched case-insensitively' => static function () use ($target): void {
        $loaded = array_map('strtoupper', $target['required_extensions']);

        Assert::same([], Laravel13Requirements::missingExtensions($loaded, $target['required_extensions']));
        $result = Laravel13Requirements::evaluate($target['minimum_php_version_id'], $loaded, true, $target);
        Assert::true($result['ok']);
        Assert::same('PASS', $result['checks'][1]['status']);
    },

    'missing extensions are reported in the configured order' => static function () use ($target, $allExtensions): void {
        $loaded = array_values(array_diff($allExtensions, ['openssl', 'pdo_mysql']));
        Assert::same(
            ['openssl', 'pdo_mysql'],
            Laravel13Requirements::missingExtensions($loaded, $target['required_extensions']),
        );

        $result = Laravel13Requirements::evaluate($target['minimum_php_version_id'], $loaded, true, $target);
        Assert::false($result['ok']);
        Assert::contains('openssl, pdo_mysql', $result['checks'][1]['detail']);
    },

    'all target gates must pass together' => static function () use ($target, $allExtensions): void {
        $result = Laravel13Requirements::evaluate($target['minimum_php_version_id'], $allExtensions, false, $target);
        Assert::false($result['ok']);
        Assert::same('FAIL', $result['checks'][2]['status']);

        $ready = Laravel13Requirements::evaluate($target['minimum_php_version_id'], $allExtensions, true, $target);
        Assert::true($ready['ok']);
        Assert::same(['PASS', 'PASS', 'PASS'], array_column($ready['checks'], 'status'));
    },

    'changing the target configuration changes the gate without code changes' => static function () use ($allExtensions, $minimum): void {
        $futureTarget = [
            'minimum_php_version_id' => $minimum + 100,
            'required_extensions' => $allExtensions,
        ];
        Assert::false(Laravel13Requirements::evaluate($minimum, $allExtensions, true, $futureTarget)['ok']);
        Assert::true(Laravel13Requirements::evaluate($minimum + 100, $allExtensions, true, $futureTarget)['ok']);
    },
];
