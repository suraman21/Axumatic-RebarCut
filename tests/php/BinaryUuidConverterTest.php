<?php

declare(strict_types=1);

use App\Auth\Uuid;
use App\Passport\BinaryUuidConverter;
use Tests\Assert;

$bytes = "\x20\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x20";
$uuid = Uuid::fromBytes($bytes);

return [
    'canonical user IDs convert in simple and explicit where clauses' => static function () use ($bytes, $uuid): void {
        $short = BinaryUuidConverter::whereArguments(['user_id', $uuid]);
        $explicit = BinaryUuidConverter::whereArguments(['user_id', '=', $uuid]);
        $qualified = BinaryUuidConverter::whereArguments(['oauth_access_tokens.user_id', '=', $uuid]);

        Assert::same($bytes, $short[1]);
        Assert::same($bytes, $explicit[2]);
        Assert::same($bytes, $qualified[2]);
    },

    'nested and associative conditions preserve non-user columns' => static function () use ($bytes, $uuid): void {
        $conditions = [
            ['user_id', '=', $uuid],
            ['revoked', '=', false],
        ];
        $nested = BinaryUuidConverter::whereArguments([$conditions]);
        $associative = BinaryUuidConverter::whereArguments([['user_id' => $uuid, 'revoked' => false]]);

        Assert::same($bytes, $nested[0][0][2]);
        Assert::false($nested[0][1][2]);
        Assert::same($bytes, $associative[0]['user_id']);
        Assert::false($associative[0]['revoked']);
    },

    'where-in and between lists convert every canonical UUID' => static function () use ($bytes, $uuid): void {
        $values = BinaryUuidConverter::list(new ArrayObject([$uuid, $bytes, 'not-a-uuid']));

        Assert::same($bytes, $values[0]);
        Assert::same($bytes, $values[1]);
        Assert::same('not-a-uuid', $values[2]);
    },

    'Laravel Arrayable key lists convert before the base where-in call' => static function () use ($bytes, $uuid): void {
        $keys = new class($uuid) {
            public function __construct(private string $id) {}
            public function toArray(): array { return [$this->id]; }
        };

        Assert::same([$bytes], BinaryUuidConverter::list($keys));
        Assert::same([$bytes, $bytes], BinaryUuidConverter::list([$uuid, $bytes]));
    },

    'bulk rows convert user IDs without changing client IDs' => static function () use ($bytes, $uuid): void {
        $row = BinaryUuidConverter::row(['user_id' => $uuid, 'client_id' => 'client-uuid']);
        $rows = BinaryUuidConverter::rows([
            ['user_id' => $uuid, 'revoked' => false],
            ['user_id' => $bytes, 'revoked' => true],
        ]);

        Assert::same($bytes, $row['user_id']);
        Assert::same('client-uuid', $row['client_id']);
        Assert::same($bytes, $rows[0]['user_id']);
        Assert::same($bytes, $rows[1]['user_id']);
        Assert::false($rows[0]['revoked']);
        Assert::true($rows[1]['revoked']);
    },

    'binary and invalid values pass through without trimming or throwing' => static function () use ($bytes, $uuid): void {
        Assert::same($bytes, BinaryUuidConverter::value($bytes));
        Assert::same('not-a-uuid', BinaryUuidConverter::value('not-a-uuid'));
        Assert::same(null, BinaryUuidConverter::value(null));
        Assert::same($bytes, BinaryUuidConverter::value($uuid));
    },

    'client owner IDs convert without changing client primary keys' => static function () use ($bytes, $uuid): void {
        $arguments = BinaryUuidConverter::whereArguments(
            ['oauth_clients.owner_id', '=', $uuid],
            ['owner_id'],
        );
        $row = BinaryUuidConverter::row([
            'owner_id' => $uuid,
            'id' => $uuid,
            'client_id' => 'client-uuid',
        ], ['owner_id']);

        Assert::same($bytes, $arguments[2]);
        Assert::same($bytes, $row['owner_id']);
        Assert::same($uuid, $row['id']);
        Assert::same('client-uuid', $row['client_id']);
    },

    'primary-key conversion is limited to actual binary UUID columns' => static function (): void {
        Assert::true(BinaryUuidConverter::isColumn('users.id', ['id', 'user_id']));
        Assert::true(BinaryUuidConverter::isColumn('oauth_clients.owner_id', ['owner_id']));
        Assert::false(BinaryUuidConverter::isColumn('oauth_clients.id', ['owner_id']));
        Assert::false(BinaryUuidConverter::isColumn('oauth_access_tokens.id', ['user_id']));
    },

    'similarly named non-user columns are not rewritten' => static function () use ($uuid): void {
        $arguments = BinaryUuidConverter::whereArguments(['other_user_id', '=', $uuid]);

        Assert::same($uuid, $arguments[2]);
    },

    'the user model primary key converts without touching token or client IDs' => static function () use ($bytes, $uuid): void {
        $arguments = BinaryUuidConverter::whereArguments(['users.id', '=', $uuid], ['id', 'user_id']);
        $token = BinaryUuidConverter::whereArguments(['tokens.id', '=', 'token-id'], ['id', 'user_id']);
        $row = BinaryUuidConverter::row(['id' => $uuid, 'user_id' => $uuid, 'client_id' => 'client-uuid'], ['id', 'user_id']);

        Assert::same($bytes, $arguments[2]);
        Assert::same('token-id', $token[2]);
        Assert::same($bytes, $row['id']);
        Assert::same($bytes, $row['user_id']);
        Assert::same('client-uuid', $row['client_id']);
    },

    'primary-key mode handles associative and bulk conditions' => static function () use ($bytes, $uuid): void {
        $conditions = BinaryUuidConverter::whereArray([
            'id' => $uuid,
            'users' => [['users.id', '=', $uuid], ['name' => ' contractor ']],
        ], ['id', 'user_id']);
        $rows = BinaryUuidConverter::rows([
            ['id' => $uuid, 'name' => 'first'],
            ['id' => $bytes, 'name' => 'second'],
        ], ['id', 'user_id']);

        Assert::same($bytes, $conditions['id']);
        Assert::same($bytes, $conditions['users'][0][2]);
        Assert::same(' contractor ', $conditions['users'][1]['name']);
        Assert::same($bytes, $rows[0]['id']);
        Assert::same($bytes, $rows[1]['id']);
        Assert::same('first', $rows[0]['name']);
    },
];
