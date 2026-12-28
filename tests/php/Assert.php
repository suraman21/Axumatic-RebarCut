<?php

declare(strict_types=1);

namespace Tests;

/**
 * Minimal assertion helper. Exists so the PHP test suite runs with no Composer
 * install and no extensions beyond json/ctype — the same conditions the agent
 * can execute in its sandbox (docs/LOCAL-SETUP.md §8).
 */
final class Assert
{
    public static int $count = 0;

    public static function same(mixed $expected, mixed $actual, string $message = ''): void
    {
        self::$count++;
        if ($expected !== $actual) {
            throw new AssertionFailed(sprintf(
                "%s\n  expected: %s\n  actual:   %s",
                $message === '' ? 'values differ' : $message,
                self::describe($expected),
                self::describe($actual),
            ));
        }
    }

    public static function true(bool $value, string $message = 'expected true'): void
    {
        self::same(true, $value, $message);
    }

    public static function false(bool $value, string $message = 'expected false'): void
    {
        self::same(false, $value, $message);
    }

    public static function null(mixed $value, string $message = 'expected null'): void
    {
        self::same(null, $value, $message);
    }

    public static function notNull(mixed $value, string $message = 'expected a value'): void
    {
        self::$count++;
        if ($value === null) {
            throw new AssertionFailed($message);
        }
    }

    public static function contains(string $needle, string $haystack, string $message = ''): void
    {
        self::$count++;
        if (!str_contains($haystack, $needle)) {
            throw new AssertionFailed(sprintf(
                "%s\n  needle:   %s\n  haystack: %s",
                $message === '' ? 'substring not found' : $message,
                $needle,
                $haystack,
            ));
        }
    }

    public static function throws(callable $fn, string $message = 'expected an exception'): \Throwable
    {
        self::$count++;
        try {
            $fn();
        } catch (\Throwable $e) {
            return $e;
        }
        throw new AssertionFailed($message);
    }

    private static function describe(mixed $value): string
    {
        if (is_string($value)) {
            return "'" . $value . "'";
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return 'null';
        }
        if (is_array($value)) {
            $json = json_encode($value, JSON_UNESCAPED_SLASHES);
            return is_string($json) ? $json : 'array';
        }
        if (is_object($value)) {
            return $value::class;
        }
        return (string) $value;
    }
}

final class AssertionFailed extends \RuntimeException
{
}
