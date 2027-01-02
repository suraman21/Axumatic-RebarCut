<?php

/**
 * Operator-only device credential commands. Run on the PHP host, never from
 * the phone and never through the public document root.
 *
 *   php scripts/device-access.php pair --device-id ANDROID_ID --name "Pixel 9"
 *   php scripts/device-access.php revoke --device-id ANDROID_ID
 *   php scripts/device-access.php list
 *
 * The pair command prints a single-use code. Enter that code in the Android
 * app's Connect device screen together with the same device id. The app then
 * receives its bearer token once; only its hash is stored by PHP.
 */

declare(strict_types=1);

use App\Storage\DeviceTokenStore;
use App\Support\Config;
use App\Support\Env;

require dirname(__DIR__) . '/bootstrap/autoload.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This command is CLI-only.\n");
    exit(1);
}

Env::load(APP_BASE_PATH . '/.env');
$config = Config::load(APP_BASE_PATH . '/config/app.php');
$store = new DeviceTokenStore($config->getString('paths.storage', APP_BASE_PATH . '/storage'));
$arguments = $argv;
array_shift($arguments);
$command = array_shift($arguments) ?? 'help';
$options = [];
for ($i = 0; $i < count($arguments); $i += 2) {
    $key = $arguments[$i];
    if (!str_starts_with($key, '--') || !array_key_exists($i + 1, $arguments)) {
        fwrite(STDERR, "Usage: php scripts/device-access.php pair --device-id ID [--name NAME]\n");
        exit(2);
    }
    $options[substr($key, 2)] = $arguments[$i + 1];
}

try {
    switch ($command) {
        case 'pair':
            $deviceId = (string) ($options['device-id'] ?? '');
            $result = $store->createPairing(
                $deviceId,
                (string) ($options['name'] ?? 'Android device'),
                $config->getInt('device.pairing_ttl_seconds', 900),
            );
            echo "Single-use pairing code (expires " . $result['expires_at'] . "):\n";
            echo $result['code'] . "\n";
            echo "Device id: " . $result['device_id'] . "\n";
            echo "Enter this code in Axumatic RebarCut → Connect this device.\n";
            break;

        case 'revoke':
            $deviceId = (string) ($options['device-id'] ?? '');
            $count = $store->revokeDevice($deviceId);
            echo "Revoked $count token(s) for $deviceId.\n";
            break;

        case 'list':
            $records = $store->listTokens();
            if ($records === []) {
                echo "No device tokens.\n";
                break;
            }
            foreach ($records as $record) {
                echo sprintf(
                    "%s | %s | created %s | expires %s | %s\n",
                    $record['id'],
                    $record['device_name'] ?? 'Android device',
                    $record['created_at'] ?? '',
                    $record['expires_at'] ?? '',
                    $record['revoked_at'] !== null ? 'revoked' : 'active',
                );
            }
            break;

        case 'prune':
            $store->prune();
            echo "Expired pairing and token records removed.\n";
            break;

        default:
            echo "Usage: php scripts/device-access.php pair --device-id ID [--name NAME]\n";
            echo "       php scripts/device-access.php revoke --device-id ID\n";
            echo "       php scripts/device-access.php list\n";
            exit($command === 'help' ? 0 : 2);
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Device access command failed: ' . $error->getMessage() . "\n");
    exit(1);
}
