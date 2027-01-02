<?php

declare(strict_types=1);

use App\Support\Laravel13Requirements;
use App\Support\TargetRequirements;
use Tests\Assert;

$target = require dirname(__DIR__, 2) . '/config/laravel.php';
$allExtensions = $target['required_extensions'];
$minimum = $target['minimum_php_version_id'];

return [
    'the PHP floor comes from the versioned target configuration' => static function () use ($target, $allExtensions, $minimum): void {
        $oldPhp = TargetRequirements::evaluate($minimum - 100, $allExtensions, true, $target);
        Assert::false($oldPhp['ok']);
        Assert::same('FAIL', $oldPhp['checks'][0]['status']);
        Assert::true(TargetRequirements::evaluate($minimum, $allExtensions, true, $target)['ok']);
        Assert::true(TargetRequirements::evaluate($minimum + 100, $allExtensions, true, $target)['ok']);
    },

    'PHP 8.4 and 8.5 satisfy the configured minimum' => static function () use ($target, $allExtensions): void {
        foreach ([80400, 80500] as $versionId) {
            $result = TargetRequirements::evaluate($versionId, $allExtensions, true, $target);
            Assert::true($result['ok']);
            Assert::same('PASS', $result['checks'][0]['status']);
        }
    },

    'loaded extension names are matched case-insensitively' => static function () use ($target): void {
        $loaded = array_map('strtoupper', $target['required_extensions']);

        Assert::same([], TargetRequirements::missingExtensions($loaded, $target['required_extensions']));
        $result = TargetRequirements::evaluate($target['minimum_php_version_id'], $loaded, true, $target);
        Assert::true($result['ok']);
        Assert::same('PASS', $result['checks'][1]['status']);
    },

    'missing extensions are reported in the configured order' => static function () use ($target, $allExtensions): void {
        $loaded = array_values(array_diff($allExtensions, ['openssl', 'pdo_mysql']));
        Assert::same(
            ['openssl', 'pdo_mysql'],
            TargetRequirements::missingExtensions($loaded, $target['required_extensions']),
        );

        $result = TargetRequirements::evaluate($target['minimum_php_version_id'], $loaded, true, $target);
        Assert::false($result['ok']);
        Assert::contains('openssl, pdo_mysql', $result['checks'][1]['detail']);
    },

    'all target gates must pass together' => static function () use ($target, $allExtensions): void {
        $result = TargetRequirements::evaluate($target['minimum_php_version_id'], $allExtensions, false, $target);
        Assert::false($result['ok']);
        Assert::same('FAIL', $result['checks'][2]['status']);

        $ready = TargetRequirements::evaluate($target['minimum_php_version_id'], $allExtensions, true, $target);
        Assert::true($ready['ok']);
        Assert::same(['PASS', 'PASS', 'PASS'], array_column($ready['checks'], 'status'));
    },

    'changing the target configuration changes the gate without code changes' => static function () use ($allExtensions, $minimum): void {
        $futureTarget = [
            'framework' => 'Laravel',
            'version' => '14',
            'minimum_php_version_id' => $minimum + 100,
            'required_extensions' => [...$allExtensions, 'future_extension'],
        ];
        $futureExtensions = [...$allExtensions, 'FUTURE_EXTENSION'];

        Assert::false(TargetRequirements::evaluate($minimum, $allExtensions, true, $futureTarget)['ok']);
        Assert::true(TargetRequirements::evaluate($minimum + 100, $futureExtensions, true, $futureTarget)['ok']);
    },

    'the target identity comes from configuration' => static function () use ($target): void {
        Assert::true(is_string($target['framework']) && trim($target['framework']) !== '');
        Assert::true(is_string($target['version']) && trim($target['version']) !== '');
        Assert::true(is_int($target['minimum_php_version_id']));
        Assert::same('12', $target['version']);
        Assert::same(80200, $target['minimum_php_version_id']);
    },

    'the legacy compatibility name delegates to the generic evaluator' => static function () use ($target, $allExtensions): void {
        $loaded = array_map('strtoupper', $allExtensions);
        $arguments = [$target['minimum_php_version_id'], $loaded, true, $target];

        Assert::same(
            TargetRequirements::evaluate(...$arguments),
            Laravel13Requirements::evaluate(...$arguments),
        );
        Assert::same(
            TargetRequirements::missingExtensions($loaded, $allExtensions),
            Laravel13Requirements::missingExtensions($loaded, $allExtensions),
        );
    },
];
