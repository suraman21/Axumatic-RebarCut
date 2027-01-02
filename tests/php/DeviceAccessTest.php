<?php

declare(strict_types=1);

use App\Http\DeviceApi;
use App\Http\DeviceAuth;
use App\Http\DeviceRateLimiter;
use App\Import\ImportException;
use App\Storage\DeviceTokenStore;
use Tests\Assert;

function device_access_test_store(): DeviceTokenStore
{
    $root = sys_get_temp_dir() . '/axumatic-device-' . bin2hex(random_bytes(4));
    @mkdir($root, 0o770, true);
    register_shutdown_function(static function () use ($root): void {
        if (!is_dir($root)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($root);
    });
    return new DeviceTokenStore($root);
}

function device_access_test_id(string $suffix): string
{
    return 'device_' . $suffix . '_' . bin2hex(random_bytes(8));
}

return [
    'a one-time pairing code exchanges for a hashed bearer token' => static function (): void {
        $store = device_access_test_store();
        $device = device_access_test_id('phone');
        $pairing = $store->createPairing($device, 'Pixel 9', 900);
        $issued = $store->pair($pairing['code'], $device, 'Pixel 9', 3600);

        Assert::same($device, $issued['device_id']);
        Assert::same('Pixel 9', $issued['device_name']);
        Assert::true(str_starts_with($issued['token'], 'axm_'));
        $record = $store->authenticate($issued['token']);
        Assert::notNull($record);
        Assert::same($issued['token_id'], $record['id']);
        Assert::null($record['revoked_at']);

        $rawRecords = file_get_contents($store->root() . '/device-access/records.json');
        Assert::false(str_contains((string) $rawRecords, $issued['token']), 'raw bearer token is not persisted');
        Assert::false(str_contains((string) $rawRecords, $pairing['code']), 'raw pairing code is not persisted');
        Assert::throws(
            static fn () => $store->pair($pairing['code'], $device, 'Pixel 9'),
            'a pairing code must be single-use',
        );
    },

    'a pairing code cannot be used by another device' => static function (): void {
        $store = device_access_test_store();
        $first = device_access_test_id('first');
        $second = device_access_test_id('second');
        $pairing = $store->createPairing($first, 'First phone');
        Assert::throws(
            static fn () => $store->pair($pairing['code'], $second, 'Second phone'),
            'device binding must be enforced',
        );
        // A failed attempt does not consume the code.
        $issued = $store->pair($pairing['code'], $first, 'First phone');
        Assert::notNull($store->authenticate($issued['token']));
    },

    'expired and revoked tokens are rejected' => static function (): void {
        $store = device_access_test_store();
        $device = device_access_test_id('expiry');
        $pairing = $store->createPairing($device, 'Expiry phone');
        $issued = $store->pair($pairing['code'], $device, 'Expiry phone');
        Assert::true($store->revoke($issued['token']));
        Assert::null($store->authenticate($issued['token']));

        $secondPairing = $store->createPairing($device, 'Expiry phone');
        $second = $store->pair($secondPairing['code'], $device, 'Expiry phone');
        $path = $store->root() . '/device-access/records.json';
        $state = json_decode((string) file_get_contents($path), true);
        foreach ($state['tokens'] as &$record) {
            if (($record['id'] ?? '') === $second['token_id']) {
                $record['expires_at'] = '2000-01-01T00:00:00Z';
            }
        }
        unset($record);
        file_put_contents($path, json_encode($state, JSON_THROW_ON_ERROR));
        Assert::null($store->authenticate($second['token']), 'expiry is checked server-side');
    },

    'device revocation revokes all tokens for that device only' => static function (): void {
        $store = device_access_test_store();
        $first = device_access_test_id('revoke-one');
        $second = device_access_test_id('revoke-two');
        $tokens = [];
        foreach ([$first, $second] as $device) {
            $pairing = $store->createPairing($device, $device);
            $tokens[$device] = $store->pair($pairing['code'], $device, $device);
        }
        Assert::same(1, $store->revokeDevice($first));
        Assert::null($store->authenticate($tokens[$first]['token']));
        Assert::notNull($store->authenticate($tokens[$second]['token']));
    },

    'production authentication is required but local compatibility can be explicit' => static function (): void {
        $store = device_access_test_store();
        $required = new DeviceAuth($store, true);
        $optional = new DeviceAuth($store, false);
        Assert::true($required->protects('/api/optimisations/abc/export.pdf'));
        Assert::true($required->protects('/api/uploads'));
        Assert::false($required->protects('/api/health'));
        $error = Assert::throws(static fn () => $required->authorize(null));
        Assert::same('E4101', $error->errorCode);
        Assert::null($optional->authorize(null));
        $error = Assert::throws(static fn () => $optional->authorize('Bearer not-a-token'));
        Assert::same('E4102', $error->errorCode);
    },

    'pairing can be disabled and bad codes use a catalogued error' => static function (): void {
        $store = device_access_test_store();
        $auth = new DeviceAuth($store, false);
        $disabled = new DeviceApi($store, $auth, false);
        $error = Assert::throws(static fn () => $disabled->pair([
            'device_id' => device_access_test_id('disabled'),
            'pairing_code' => 'axm_pair_invalid',
        ]));
        Assert::same('E4103', $error->errorCode);

        $enabled = new DeviceApi($store, $auth, true);
        $error = Assert::throws(static fn () => $enabled->pair([
            'device_id' => device_access_test_id('bad-code'),
            'pairing_code' => 'axm_pair_invalid',
        ]));
        Assert::same('E4104', $error->errorCode);
    },

    'pairing attempts are rate limited per device and client' => static function (): void {
        $store = device_access_test_store();
        $limiter = new DeviceRateLimiter($store->root());
        Assert::true($limiter->hit('client-a', 2, 900));
        Assert::true($limiter->hit('client-a', 2, 900));
        Assert::false($limiter->hit('client-a', 2, 900));
        Assert::true($limiter->hit('client-b', 2, 900));
    },
];
