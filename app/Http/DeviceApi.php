<?php

declare(strict_types=1);

namespace App\Http;

use App\Import\ImportException;
use App\Storage\DeviceTokenStore;

/** HTTP-facing operations for non-account Android device pairing. */
final class DeviceApi
{
    public function __construct(
        private readonly DeviceTokenStore $store,
        private readonly DeviceAuth $auth,
        private readonly bool $pairingEnabled,
        private readonly int $pairingTtlSeconds = 900,
        private readonly int $tokenTtlSeconds = 2_592_000,
        private readonly ?DeviceRateLimiter $rateLimiter = null,
        private readonly int $pairingRateLimit = 5,
        private readonly int $pairingRateWindowSeconds = 900,
    ) {
    }

    /**
     * @param array<string,mixed> $body device_id, device_name, pairing_code
     * @return array<string,mixed>
     */
    public function pair(array $body, string $clientKey = ''): array
    {
        if (!$this->pairingEnabled) {
            throw new ImportException('E4103', 'Device pairing is disabled on this server.');
        }
        if ($this->rateLimiter !== null && $clientKey !== '') {
            $allowed = $this->rateLimiter->hit(
                $clientKey,
                $this->pairingRateLimit,
                $this->pairingRateWindowSeconds,
            );
            if (!$allowed) {
                throw new ImportException('E4105', 'Wait before trying another pairing code.');
            }
        }
        try {
            $result = $this->store->pair(
                (string) ($body['pairing_code'] ?? ''),
                (string) ($body['device_id'] ?? ''),
                (string) ($body['device_name'] ?? 'Android device'),
                $this->tokenTtlSeconds,
            );
        } catch (\InvalidArgumentException $error) {
            throw new ImportException('E4104', $error->getMessage(), [
                'reason' => 'invalid_or_expired_pairing_code',
            ]);
        }

        return [
            'device' => [
                'id' => $result['device_id'],
                'name' => $result['device_name'],
                'expires_at' => $result['expires_at'],
            ],
            'token' => $result['token'],
            'token_id' => $result['token_id'],
        ];
    }

    /** Revoke the currently presented token; no account or email is involved. */
    public function revoke(?string $authorization): array
    {
        $record = $this->auth->authorize($authorization);
        if ($record === null || !preg_match('/^Bearer\s+([^\s]+)$/i', trim((string) $authorization), $matches)) {
            throw new ImportException('E4102', 'The device credential is invalid, expired or revoked.');
        }
        $this->store->revoke($matches[1]);
        return ['revoked' => true];
    }
}
