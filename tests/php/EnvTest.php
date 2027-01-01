<?php

declare(strict_types=1);

use App\Support\Env;
use Tests\Assert;

return [
    'parses simple key=value pairs' => static function (): void {
        $vars = Env::parse("APP_ENV=local\nDB_PORT=3306\n");
        Assert::same('local', $vars['APP_ENV']);
        Assert::same('3306', $vars['DB_PORT']);
        Assert::same(2, count($vars));
    },

    'ignores comments, blank lines and junk' => static function (): void {
        $vars = Env::parse("# comment\n\n  \nnot a pair\nKEY=value\n");
        Assert::same(['KEY' => 'value'], $vars);
    },

    'strips surrounding quotes but keeps inner characters' => static function (): void {
        $vars = Env::parse("A=\"quoted value\"\nB='single'\nC=\"has space\"\n");
        Assert::same('quoted value', $vars['A']);
        Assert::same('single', $vars['B']);
        Assert::same('has space', $vars['C']);
    },

    'keeps windows paths and dollar signs literally' => static function (): void {
        $vars = Env::parse("PYTHON_BIN=C:\\dev\\rebar\\.venv\\Scripts\\python.exe\nPASS=a\$b\\c\n");
        Assert::same('C:\\dev\\rebar\\.venv\\Scripts\\python.exe', $vars['PYTHON_BIN']);
        Assert::same('a$b\\c', $vars['PASS']);
    },

    'handles CRLF line endings' => static function (): void {
        $vars = Env::parse("A=1\r\nB=2\r\n");
        Assert::same('1', $vars['A']);
        Assert::same('2', $vars['B']);
    },

    'supports the export prefix and empty values' => static function (): void {
        $vars = Env::parse("export FOO=bar\nEMPTY=\n");
        Assert::same('bar', $vars['FOO']);
        Assert::same('', $vars['EMPTY']);
    },

    'getInt falls back on non-numeric values' => static function (): void {
        putenv('RC_TEST_INT=42');
        putenv('RC_TEST_BAD=not-a-number');
        Assert::same(42, Env::getInt('RC_TEST_INT', 0));
        Assert::same(7, Env::getInt('RC_TEST_BAD', 7));
        Assert::same(9, Env::getInt('RC_TEST_ABSENT', 9));
    },

    'getBool accepts common truthy spellings' => static function (): void {
        foreach (['1', 'true', 'TRUE', 'yes', 'on'] as $i => $truthy) {
            putenv('RC_TEST_BOOL_' . $i . '=' . $truthy);
            Assert::true(Env::getBool('RC_TEST_BOOL_' . $i), 'truthy: ' . $truthy);
        }
        putenv('RC_TEST_BOOL_NO=0');
        Assert::false(Env::getBool('RC_TEST_BOOL_NO'));
        Assert::true(Env::getBool('RC_TEST_ABSENT', true));
    },

    'reads values populated by Laravel without requiring putenv' => static function (): void {
        $key = 'RC_TEST_LARAVEL_ENV';
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
        try {
            $_ENV[$key] = 'from-laravel-env';
            Assert::same('from-laravel-env', Env::get($key));
            unset($_ENV[$key]);
            $_SERVER[$key] = 'from-laravel-server';
            Assert::same('from-laravel-server', Env::get($key));
        } finally {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
    },

    'load returns empty array for a missing file' => static function (): void {
        Assert::same([], Env::load('/nonexistent/path/to/.env'));
    },
];
