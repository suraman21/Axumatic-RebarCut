<?php

declare(strict_types=1);

namespace App\Http;

use RuntimeException;

/** Small file-backed sliding-window limiter for public pairing attempts. */
final class DeviceRateLimiter
{
    public function __construct(private readonly string $root)
    {
    }

    /**
     * Record one attempt and return false when the key exceeded its budget.
     * The key is hashed before it reaches a filename.
     */
    public function hit(string $key, int $limit = 5, int $windowSeconds = 900): bool
    {
        $limit = max(1, $limit);
        $windowSeconds = max(1, $windowSeconds);
        $directory = $this->root . DIRECTORY_SEPARATOR . 'device-access' . DIRECTORY_SEPARATOR . 'pairing-attempts';
        if (!is_dir($directory) && !@mkdir($directory, 0o770, true) && !is_dir($directory)) {
            throw new RuntimeException('the pairing rate-limit directory could not be created');
        }
        $path = $directory . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
        $lock = @fopen($path . '.lock', 'c+');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException('the pairing rate-limit lock could not be acquired');
        }

        try {
            $now = time();
            $raw = is_file($path) ? @file_get_contents($path) : false;
            $decoded = is_string($raw) ? json_decode($raw, true) : [];
            $times = is_array($decoded) ? array_values(array_filter($decoded, 'is_int')) : [];
            $times = array_values(array_filter($times, static fn (int $time): bool => $time > $now - $windowSeconds));
            $times[] = $now;
            $allowed = count($times) <= $limit;
            if ($allowed) {
                $temporary = @tempnam($directory, '.attempts-');
                if ($temporary === false
                    || @file_put_contents($temporary, json_encode($times, JSON_THROW_ON_ERROR), LOCK_EX) === false
                    || !@rename($temporary, $path)
                ) {
                    if (is_string($temporary)) {
                        @unlink($temporary);
                    }
                    throw new RuntimeException('the pairing rate limit could not be written');
                }
                @chmod($path, 0o600);
            }
            return $allowed;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
