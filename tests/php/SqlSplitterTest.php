<?php

declare(strict_types=1);

use App\Support\SqlSplitter;
use Tests\Assert;

return [
    'splits multiple statements' => static function (): void {
        $parts = SqlSplitter::split("CREATE TABLE a (id INT);\nCREATE TABLE b (id INT);\n");
        Assert::same(2, count($parts));
        Assert::contains('CREATE TABLE a', $parts[0]);
        Assert::contains('CREATE TABLE b', $parts[1]);
        Assert::false(str_ends_with($parts[0], ';'), 'terminator should be stripped');
    },

    'ignores semicolons inside quoted strings' => static function (): void {
        $parts = SqlSplitter::split("INSERT INTO t VALUES ('a;b');\nSELECT 1;");
        Assert::same(2, count($parts));
        Assert::contains("'a;b'", $parts[0]);
    },

    'keeps a statement that has no trailing semicolon' => static function (): void {
        $parts = SqlSplitter::split('SELECT 1');
        Assert::same(['SELECT 1'], $parts);
    },

    'strips line comments' => static function (): void {
        $sql = "-- a comment; with a semicolon\nSELECT 1;\n# hash comment\nSELECT 2;";
        $parts = SqlSplitter::split($sql);
        Assert::same(2, count($parts));
        Assert::false(str_contains($parts[0], 'comment'), 'comment leaked into statement: ' . $parts[0]);
        Assert::contains('SELECT 1', $parts[0]);
    },

    'strips block comments including multi-line' => static function (): void {
        $sql = "/* header\n   spanning lines; with semicolon */\nCREATE TABLE x (id INT);";
        $parts = SqlSplitter::split($sql);
        Assert::same(1, count($parts));
        Assert::contains('CREATE TABLE x', $parts[0]);
        Assert::false(str_contains($parts[0], 'spanning'), 'block comment leaked');
    },

    'handles escaped quotes' => static function (): void {
        $parts = SqlSplitter::split("INSERT INTO t VALUES ('it\\'s; fine');\nSELECT 1;");
        Assert::same(2, count($parts));
        Assert::contains("it\\'s; fine", $parts[0]);
    },

    'handles CRLF and blank statements' => static function (): void {
        $parts = SqlSplitter::split("SELECT 1;\r\n\r\n;\r\nSELECT 2;\r\n");
        Assert::same(2, count($parts));
    },

    'returns nothing for empty or comment-only input' => static function (): void {
        Assert::same([], SqlSplitter::split(''));
        Assert::same([], SqlSplitter::split("-- nothing here\n\n"));
    },

    'splits the real migration files into runnable statements' => static function (): void {
        $dir = dirname(__DIR__, 2) . '/database/migrations';
        $files = glob($dir . '/*.sql') ?: [];
        Assert::true(count($files) >= 3, 'expected at least three migration files');
        foreach ($files as $file) {
            $parts = SqlSplitter::split((string) file_get_contents($file));
            Assert::true($parts !== [], 'no statements in ' . basename($file));
            foreach ($parts as $statement) {
                Assert::true(
                    stripos($statement, 'CREATE TABLE') === 0
                    || stripos($statement, 'INSERT') === 0
                    || stripos($statement, 'ALTER TABLE') === 0
                    || stripos($statement, 'DROP TABLE') === 0,
                    'unexpected statement start in ' . basename($file) . ': ' . substr($statement, 0, 40)
                );
            }
        }
    },
];
