<?php

declare(strict_types=1);

namespace App\Storage;

use RuntimeException;

/**
 * File-backed, one-time device pairing and bearer-token records.
 *
 * This is deliberately not a user/account store. A pairing code is created by
 * the server operator (see scripts/device-access.php), consumed once by the
 * Android app, and exchanged for a random bearer token. Only SHA-256 hashes of
 * pairing codes and tokens are written to disk. The raw token is returned once
 * and must then be kept in Android secure storage.
 *
 * All mutations use an flock + temporary-file + rename sequence. That matters
 * on shared hosting: two phones must not be able to consume the same code or
 * overwrite each other's token records.
 */
final class DeviceTokenStore
{
    private const PREFIX = 'axm_';
    private const PAIR_PREFIX = 'axm_pair_';

    public function __construct(private readonly string $root)
    {
    }

    public function root(): string
    {
        return $this->root;
    }

    /**
     * Create a one-time pairing code for an operator-provisioned device.
     *
     * @return array{code:string,device_id:string,expires_at:string}
     */
    public function createPairing(string $deviceId, string $deviceName, int $ttlSeconds = 900): array
    {
        $deviceId = self::deviceId($deviceId);
        $deviceName = self::deviceName($deviceName);
        $code = self::PAIR_PREFIX . self::randomUrl();
        $hash = self::hash($code);
        $expires = time() + max(60, $ttlSeconds);
        $record = [
            'id' => FileStore::newId(),
            'device_id_hash' => self::hash($deviceId),
            'device_name' => $deviceName,
            'created_at' => self::timestamp(time()),
            'expires_at' => self::timestamp($expires),
            'used_at' => null,
        ];

        $this->mutate(static function (array &$state) use ($hash, $record): void {
            $state['pairings'][$hash] = $record;
            $state['pairings'] = self::prunePairings($state['pairings']);
        });

        return ['code' => $code, 'device_id' => $deviceId, 'expires_at' => $record['expires_at']];
    }

    /**
     * Consume a pairing code and issue a token. The raw token is never stored.
     *
     * @return array{token:string,token_id:string,device_id:string,device_name:string,expires_at:string}
     */
    public function pair(string $code, string $deviceId, string $deviceName, int $ttlSeconds = 2_592_000): array
    {
        $deviceId = self::deviceId($deviceId);
        $deviceName = self::deviceName($deviceName);
        $code = trim($code);
        if (!str_starts_with($code, self::PAIR_PREFIX) || strlen($code) < 32) {
            throw new \InvalidArgumentException('invalid pairing code');
        }
        $codeHash = self::hash($code);
        $token = self::PREFIX . self::randomUrl();
        $tokenHash = self::hash($token);
        $now = time();
        $expires = $now + max(3600, $ttlSeconds);
        $tokenId = FileStore::newId();
        $issued = null;

        $this->mutate(static function (array &$state) use (
            $codeHash,
            $deviceId,
            $deviceName,
            $tokenHash,
            $tokenId,
            $now,
            $expires,
            &$issued
        ): void {
            $pairing = $state['pairings'][$codeHash] ?? null;
            if (!is_array($pairing) || ($pairing['used_at'] ?? null) !== null) {
                throw new \InvalidArgumentException('pairing code is invalid or already used');
            }
            if (strtotime((string) $pairing['expires_at']) <= $now) {
                throw new \InvalidArgumentException('pairing code has expired');
            }
            if (!hash_equals((string) $pairing['device_id_hash'], self::hash($deviceId))) {
                throw new \InvalidArgumentException('pairing code belongs to another device');
            }

            $record = [
                'id' => $tokenId,
                'device_id_hash' => self::hash($deviceId),
                'device_name' => $deviceName !== '' ? $deviceName : (string) ($pairing['device_name'] ?? 'Android device'),
                'created_at' => self::timestamp($now),
                'expires_at' => self::timestamp($expires),
                'revoked_at' => null,
                'last_used_at' => null,
            ];
            $state['tokens'][$tokenHash] = $record;
            $state['pairings'][$codeHash]['used_at'] = self::timestamp($now);
            $state['tokens'] = self::pruneTokens($state['tokens']);
            $issued = $record;
        });

        if (!is_array($issued)) {
            throw new RuntimeException('the device token could not be issued');
        }

        return [
            'token' => $token,
            'token_id' => $tokenId,
            'device_id' => $deviceId,
            'device_name' => (string) $issued['device_name'],
            'expires_at' => (string) $issued['expires_at'],
        ];
    }

    /**
     * Return the active token record, or null for an unknown/revoked/expired
     * token. The caller receives no token hash or other secret material.
     *
     * @return array<string,mixed>|null
     */
    public function authenticate(string $token, ?int $now = null): ?array
    {
        if (!str_starts_with($token, self::PREFIX) || strlen($token) < 32) {
            return null;
        }
        $hash = self::hash($token);
        $now ??= time();
        $record = null;
        $this->mutate(static function (array &$state) use ($hash, $now, &$record): void {
            $candidate = $state['tokens'][$hash] ?? null;
            if (!is_array($candidate)) {
                return;
            }
            if (($candidate['revoked_at'] ?? null) !== null || strtotime((string) $candidate['expires_at']) <= $now) {
                return;
            }
            $candidate['last_used_at'] = self::timestamp($now);
            $state['tokens'][$hash] = $candidate;
            $record = $candidate;
        });

        return $record;
    }

    /** Revoke the token represented by a raw bearer token. */
    public function revoke(string $token): bool
    {
        $hash = self::hash($token);
        $revoked = false;
        $this->mutate(static function (array &$state) use ($hash, &$revoked): void {
            if (!isset($state['tokens'][$hash]) || !is_array($state['tokens'][$hash])) {
                return;
            }
            $state['tokens'][$hash]['revoked_at'] = self::timestamp(time());
            $revoked = true;
        });
        return $revoked;
    }

    /** Revoke every active token belonging to one device identifier. */
    public function revokeDevice(string $deviceId): int
    {
        $deviceHash = self::hash(self::deviceId($deviceId));
        $count = 0;
        $this->mutate(static function (array &$state) use ($deviceHash, &$count): void {
            foreach ($state['tokens'] as $hash => $record) {
                if (!is_array($record) || !hash_equals($deviceHash, (string) ($record['device_id_hash'] ?? ''))) {
                    continue;
                }
                if (($record['revoked_at'] ?? null) === null) {
                    $state['tokens'][$hash]['revoked_at'] = self::timestamp(time());
                    $count++;
                }
            }
        });
        return $count;
    }

    /** @return list<array<string,mixed>> operator-facing metadata, newest first */
    public function listTokens(): array
    {
        $state = $this->read();
        $records = array_values($state['tokens']);
        usort($records, static fn (array $a, array $b): int =>
            strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
        return array_map(static function (array $record): array {
            unset($record['device_id_hash']);
            return $record;
        }, $records);
    }

    /** Remove expired pairing attempts and expired/revoked tokens. */
    public function prune(): void
    {
        $this->mutate(static function (array &$state): void {
            $state['pairings'] = self::prunePairings($state['pairings']);
            $state['tokens'] = self::pruneTokens($state['tokens']);
        });
    }

    private function mutate(callable $mutation): void
    {
        $directory = $this->root . DIRECTORY_SEPARATOR . 'device-access';
        if (!is_dir($directory) && !@mkdir($directory, 0o770, true) && !is_dir($directory)) {
            throw new RuntimeException('the device-access directory could not be created');
        }
        $lock = @fopen($directory . DIRECTORY_SEPARATOR . 'access.lock', 'c+');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException('the device-access lock could not be acquired');
        }

        try {
            $state = $this->readUnlocked($directory);
            $mutation($state);
            $this->writeUnlocked($directory, $state);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{pairings:array<string,array<string,mixed>>,tokens:array<string,array<string,mixed>>} */
    private function read(): array
    {
        $directory = $this->root . DIRECTORY_SEPARATOR . 'device-access';
        return $this->readUnlocked($directory);
    }

    /** @return array{pairings:array<string,array<string,mixed>>,tokens:array<string,array<string,mixed>>} */
    private function readUnlocked(string $directory): array
    {
        $path = $directory . DIRECTORY_SEPARATOR . 'records.json';
        if (!is_file($path)) {
            return ['pairings' => [], 'tokens' => []];
        }
        $raw = @file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            throw new RuntimeException('device-access records are not readable');
        }
        return [
            'pairings' => is_array($decoded['pairings'] ?? null) ? $decoded['pairings'] : [],
            'tokens' => is_array($decoded['tokens'] ?? null) ? $decoded['tokens'] : [],
        ];
    }

    /** @param array{pairings:array<string,array<string,mixed>>,tokens:array<string,array<string,mixed>>} $state */
    private function writeUnlocked(string $directory, array $state): void
    {
        $path = $directory . DIRECTORY_SEPARATOR . 'records.json';
        $temporary = @tempnam($directory, '.records-');
        if ($temporary === false) {
            throw new RuntimeException('a temporary device-access file could not be created');
        }
        $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (@file_put_contents($temporary, $json, LOCK_EX) === false || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('device-access records could not be written');
        }
        @chmod($path, 0o600);
    }

    /** @param array<string,array<string,mixed>> $records */
    private static function prunePairings(array $records): array
    {
        $now = time();
        foreach ($records as $hash => $record) {
            if (!is_array($record) || strtotime((string) ($record['expires_at'] ?? '')) <= $now - 86400) {
                unset($records[$hash]);
            }
        }
        return $records;
    }

    /** @param array<string,array<string,mixed>> $records */
    private static function pruneTokens(array $records): array
    {
        $now = time();
        foreach ($records as $hash => $record) {
            if (!is_array($record) || strtotime((string) ($record['expires_at'] ?? '')) <= $now) {
                unset($records[$hash]);
            }
        }
        return $records;
    }

    private static function deviceId(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^[A-Za-z0-9_-]{16,128}$/', $value) !== 1) {
            throw new \InvalidArgumentException('device id must contain 16–128 letters, digits, _ or -');
        }
        return $value;
    }

    private static function deviceName(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return 'Android device';
        }
        if (strlen($value) > 80 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new \InvalidArgumentException('device name is too long or contains control characters');
        }
        return $value;
    }

    private static function randomUrl(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private static function hash(string $value): string
    {
        return hash('sha256', $value);
    }

    private static function timestamp(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }
}
