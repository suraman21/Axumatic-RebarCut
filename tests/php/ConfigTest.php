<?php

declare(strict_types=1);

use App\Support\Config;
use Tests\Assert;

return [
    'reads nested keys with dot notation' => static function (): void {
        $config = new Config(['python' => ['bin' => '/usr/bin/python3']]);
        Assert::same('/usr/bin/python3', $config->get('python.bin'));
    },

    'returns the default for a missing key' => static function (): void {
        $config = new Config(['a' => ['b' => 1]]);
        Assert::same('fallback', $config->get('a.missing', 'fallback'));
        Assert::same('fallback', $config->get('nope.nothing', 'fallback'));
    },

    'typed getters coerce safely' => static function (): void {
        $config = new Config([
            'n' => '30',
            'f' => '1.5',
            'b' => '1',
            'zero' => '0',
            'arr' => [1, 2],
        ]);
        Assert::same(30, $config->getInt('n'));
        Assert::same(0, $config->getInt('f'));
        Assert::same(true, $config->getBool('b'));
        Assert::same(false, $config->getBool('zero'));
        Assert::same('', $config->getString('arr'));
    },

    'isLocal is true only for local and testing' => static function (): void {
        Assert::true((new Config(['app' => ['env' => 'local']]))->isLocal());
        Assert::true((new Config(['app' => ['env' => 'testing']]))->isLocal());
        Assert::false((new Config(['app' => ['env' => 'production']]))->isLocal());
        Assert::false((new Config([]))->isLocal());
    },

    'device authentication fails closed for unknown application environments' => static function (): void {
        $keys = ['APP_ENV', 'DEVICE_AUTH_REQUIRED'];
        $previous = [];
        foreach ($keys as $key) {
            $previous[$key] = getenv($key);
            putenv($key);
        }

        try {
            foreach (['local' => false, 'testing' => false, 'production' => true, 'Production' => true, 'staging' => true] as $environment => $required) {
                putenv('APP_ENV=' . $environment);
                $config = require dirname(__DIR__, 2) . '/config/app.php';
                Assert::same($required, $config['device']['required'], $environment . ' must use the fail-closed default');
            }

            putenv('APP_ENV=production');
            putenv('DEVICE_AUTH_REQUIRED=false');
            $config = require dirname(__DIR__, 2) . '/config/app.php';
            Assert::false($config['device']['required'], 'an explicit local/test override remains available');

            putenv('APP_ENV=local');
            putenv('DEVICE_AUTH_REQUIRED=true');
            $config = require dirname(__DIR__, 2) . '/config/app.php';
            Assert::true($config['device']['required'], 'an explicit local/test lock remains available');
        } finally {
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    },

    'load returns an empty config when the file is absent' => static function (): void {
        $config = Config::load('/nonexistent/config.php');
        Assert::same([], $config->all());
    },
];
