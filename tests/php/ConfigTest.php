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

    'load returns an empty config when the file is absent' => static function (): void {
        $config = Config::load('/nonexistent/config.php');
        Assert::same([], $config->all());
    },
];
