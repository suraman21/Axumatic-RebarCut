<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Array configuration with dot access, e.g. Config::get('python.bin').
 */
final class Config
{
    /** @param array<string,mixed> $items */
    public function __construct(private array $items)
    {
    }

    public static function load(string $file): self
    {
        if (!is_file($file)) {
            return new self([]);
        }
        /** @var mixed $data */
        $data = require $file;
        return new self(is_array($data) ? $data : []);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->items;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }
        return $value;
    }

    public function getString(string $key, string $default = ''): string
    {
        $value = $this->get($key, $default);
        return is_scalar($value) ? (string) $value : $default;
    }

    public function getInt(string $key, int $default = 0): int
    {
        $value = $this->get($key, $default);
        if (is_int($value)) {
            return $value;
        }
        // Reject "1.5", "30s", "" — a config integer must be an integer.
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value))) {
            return (int) trim($value);
        }
        return $default;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $value = $this->get($key, $default);
        return is_bool($value) ? $value : (bool) $value;
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        return $this->items;
    }

    public function isLocal(): bool
    {
        return in_array($this->getString('app.env', 'production'), ['local', 'testing'], true);
    }
}
