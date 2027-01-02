<?php

declare(strict_types=1);

namespace App\Http;

use App\Import\ImportException;
use App\Storage\DeviceTokenStore;

/**
 * Request authentication for the shared saved-project API.
 *
 * Local/test installs may run in compatibility mode so the existing React
 * client keeps working without a device credential. Production must set
 * DEVICE_AUTH_REQUIRED=true. In either mode, a supplied credential is always
 * verified: a revoked or malformed token is never silently treated as a
 * anonymous browser request.
 */
final class DeviceAuth
{
    public function __construct(
        private readonly DeviceTokenStore $store,
        private readonly bool $required,
    ) {
    }

    public function required(): bool
    {
        return $this->required;
    }

    /** Only saved-project resources need a credential; health/discovery do not. */
    public function protects(string $uri): bool
    {
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) ? $path : '/';
        return $path === '/api/uploads'
            || str_starts_with($path, '/api/uploads/')
            || $path === '/api/optimisations'
            || str_starts_with($path, '/api/optimisations/');
    }

    /**
     * @return array<string,mixed>|null the active device record, or null in
     *         compatibility mode when no credential was supplied
     * @throws ImportException E4101/E4102
     */
    public function authorize(?string $authorization): ?array
    {
        $authorization = trim((string) $authorization);
        if ($authorization === '') {
            if ($this->required) {
                throw new ImportException('E4101', 'Connect this device before using the saved-project workspace.');
            }
            return null;
        }
        if (preg_match('/^Bearer\s+([^\s]+)$/i', $authorization, $matches) !== 1) {
            throw new ImportException('E4102', 'The device credential is invalid, expired or revoked.');
        }
        $record = $this->store->authenticate($matches[1]);
        if ($record === null) {
            throw new ImportException('E4102', 'The device credential is invalid, expired or revoked.');
        }
        return $record;
    }
}
