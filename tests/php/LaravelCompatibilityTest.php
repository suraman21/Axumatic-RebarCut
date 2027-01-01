<?php

declare(strict_types=1);

use App\Auth\Uuid;
use App\Support\MigrationSet;
use App\Support\SqlSplitter;
use Tests\Assert;

$root = dirname(__DIR__, 2);
$migrationPath = $root . '/database/migrations/0005_laravel_auth_compatibility.sql';
$sql = (string) file_get_contents($migrationPath);
$statements = SqlSplitter::split($sql);

return [
    'binary UUID octets survive a canonical UUID round trip without trimming' => static function (): void {
        $bytes = "\x20\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x20";
        $canonical = Uuid::fromBytes($bytes);
        Assert::same(36, strlen($canonical));
        Assert::same($bytes, Uuid::toBytes($canonical));
    },

    'the additive migration is valid in the existing forward-only plan' => static function () use ($root): void {
        $contents = [];
        foreach (glob($root . '/database/migrations/*.sql') ?: [] as $path) {
            $contents[basename($path)] = (string) file_get_contents($path);
        }
        $plan = MigrationSet::plan($contents, []);
        Assert::false($plan['blocked'], implode("\n", $plan['problems']));
        $step = null;
        foreach ($plan['steps'] as $candidate) {
            if ($candidate['name'] === '0005_laravel_auth_compatibility.sql') {
                $step = $candidate;
            }
        }
        Assert::notNull($step);
        Assert::same('pending', $step['state']);
    },

    'authentication package routes stay disabled until the approved flows exist' => static function () use ($root): void {
        $provider = (string) file_get_contents($root . '/app/Providers/AppServiceProvider.php');
        $frontController = (string) file_get_contents($root . '/public/index.php');

        Assert::contains('Fortify::ignoreRoutes()', $provider);
        Assert::contains('Passport::ignoreRoutes()', $provider);
        Assert::contains('Passport::$registersJsonApiRoutes = false;', $provider);
        Assert::contains('Passport::$deviceCodeGrantEnabled = false;', $provider);
        Assert::contains('Passport::$passwordGrantEnabled = false;', $provider);
        Assert::contains('Passport::$implicitGrantEnabled = false;', $provider);
        Assert::false(str_contains($frontController, 'LARAVEL_ENABLED'));
        Assert::false(str_contains($frontController, 'bootstrap/app.php'));
    },

    'binary UUID builders cover Laravel multi-key and Passport query paths' => static function () use ($root): void {
        $builder = (string) file_get_contents($root . '/app/Passport/BinaryUuidBuilder.php');
        $passport = (string) file_get_contents($root . '/app/Passport/Concerns/ConvertsUserIdToBinary.php');

        Assert::contains('public function whereKey($id)', $builder);
        Assert::contains('return parent::whereKey($this->convertKey($id));', $builder);
        Assert::contains('public function whereKeyNot($id)', $builder);
        Assert::contains('BinaryUuidConverter::list($id)', $builder);
        Assert::contains('isBinaryUuidPrimaryKey()', $builder);
        Assert::contains('getQualifiedKeyName()', $builder);
        Assert::contains('return new BinaryUuidBuilder($query);', $passport);
    },

    'Passport ownership and device user IDs have binary model adapters' => static function () use ($root): void {
        $provider = (string) file_get_contents($root . '/app/Providers/AppServiceProvider.php');
        $ownerAdapter = (string) file_get_contents($root . '/app/Passport/Concerns/ConvertsOwnerIdToBinary.php');
        $deviceModel = (string) file_get_contents($root . '/app/Passport/DeviceCode.php');

        Assert::contains('Passport::useClientModel(Client::class);', $provider);
        Assert::contains('Passport::useDeviceCodeModel(DeviceCode::class);', $provider);
        Assert::contains("new BinaryUuidBuilder(\$query, ['owner_id'])", $ownerAdapter);
        Assert::contains('setOwnerIdAttribute', $ownerAdapter);
        Assert::contains('ConvertsUserIdToBinary', $deviceModel);
    },

    'the compatibility migration only adds its intended tables and verification metadata' => static function () use ($sql, $statements): void {
        Assert::same(1, substr_count($sql, 'ALTER TABLE users'));
        Assert::contains('ADD COLUMN email_verified_at DATETIME NULL', $sql);
        Assert::contains('user_id    BINARY(16)', $sql);
        Assert::contains('client_id  CHAR(36)', $sql);

        $created = [];
        foreach ($statements as $statement) {
            if (preg_match('/^CREATE TABLE IF NOT EXISTS ([a-z0-9_]+)/i', $statement, $matches) === 1) {
                $created[] = strtolower($matches[1]);
            }
            Assert::false(
                preg_match('/^CREATE TABLE(?: IF NOT EXISTS)? (?:users|sessions|cache|jobs)\b/i', $statement) === 1,
                'Laravel default schema must not be copied into the existing database',
            );
        }
        Assert::same([
            'password_reset_tokens',
            'oauth_clients',
            'oauth_auth_codes',
            'oauth_access_tokens',
            'oauth_refresh_tokens',
            'oauth_device_codes',
        ], $created);
    },
];
