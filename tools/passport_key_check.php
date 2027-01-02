<?php

/**
 * Read-only Passport key deployment check.
 *
 * Usage: php tools/passport_key_check.php [--private=PATH] [--public=PATH]
 * The command never prints or writes key material. It is intentionally separate
 * from migrations and from application boot so a bad deployment key cannot be
 * hidden by a successful route or unit test.
 */

declare(strict_types=1);

$options = getopt('', ['private:', 'public:']);
$base = dirname(__DIR__);
$private = (string) ($options['private'] ?? $base.'/storage/oauth-private.key');
$public = (string) ($options['public'] ?? $base.'/storage/oauth-public.key');
$errors = [];
$result = ['ok' => true, 'private' => [], 'public' => []];

$inspect = static function (string $path, bool $privateKey) use (&$errors, &$result): void {
    $label = $privateKey ? 'private' : 'public';
    if (!is_file($path) || !is_readable($path)) {
        $errors[] = $label.' key is missing or unreadable.';
        $result[$label] = ['readable' => false];
        return;
    }

    $contents = file_get_contents($path);
    if ($contents === false || trim($contents) === '') {
        $errors[] = $label.' key is empty or unreadable.';
        $result[$label] = ['readable' => false];
        return;
    }

    $key = $privateKey ? openssl_pkey_get_private($contents) : openssl_pkey_get_public($contents);
    $details = $key === false ? false : openssl_pkey_get_details($key);
    if ($details === false) {
        $errors[] = $label.' key is not a valid OpenSSL key.';
        $result[$label] = ['readable' => true, 'valid' => false];
        return;
    }

    $type = (int) ($details['type'] ?? -1);
    $bits = (int) ($details['bits'] ?? 0);
    $validType = $type === OPENSSL_KEYTYPE_RSA || $type === OPENSSL_KEYTYPE_EC;
    $validSize = ($type === OPENSSL_KEYTYPE_RSA && $bits >= 2048)
        || ($type === OPENSSL_KEYTYPE_EC && $bits >= 256);
    if (!$validType || !$validSize) {
        $errors[] = $label.' key has an unsupported type or insufficient size.';
    }

    $permissions = null;
    if (PHP_OS_FAMILY !== 'Windows') {
        $permissions = sprintf('%04o', fileperms($path) & 0777);
        $allowed = $privateKey ? ['0400', '0600'] : ['0400', '0444', '0600', '0644'];
        if (!in_array($permissions, $allowed, true)) {
            $errors[] = $label.' key permissions are unsafe; use 0600 for the private key and 0644 or owner-only 0600 for the public key.';
        }
    }

    $result[$label] = [
        'readable' => true,
        'valid' => $validType && $validSize,
        'type' => $type === OPENSSL_KEYTYPE_RSA ? 'RSA' : ($type === OPENSSL_KEYTYPE_EC ? 'EC' : 'unsupported'),
        'bits' => $bits,
        'permissions' => $permissions,
    ];
};

$inspect($private, true);
$inspect($public, false);
$result['ok'] = $errors === [];
$result['errors'] = $errors;

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), PHP_EOL;
exit($result['ok'] ? 0 : 1);
