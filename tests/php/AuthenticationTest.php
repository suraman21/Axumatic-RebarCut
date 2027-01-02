<?php

declare(strict_types=1);

use App\Auth\AuthException;
use App\Auth\AuthenticatedUser;
use App\Auth\Authentication;
use App\Auth\Authorizer;
use App\Auth\ClerkJwtVerifier;
use App\Auth\TokenVerifier;
use App\Auth\UserRepository;
use App\Auth\Uuid;
use App\Http\ApiResponse;
use Tests\Assert;

return [
    'internal identities are permanent UUIDv4 values with binary round trips' => static function (): void {
        $id = Uuid::v4();
        Assert::same(36, strlen($id));
        Assert::same('4', $id[14]);
        Assert::true(in_array($id[19], ['8', '9', 'a', 'b'], true));
        Assert::same($id, Uuid::fromBytes(Uuid::toBytes($id)));
        Assert::same($id, Uuid::normalize(str_replace('-', '', $id)));
        Assert::true(Uuid::isValid($id));
        Assert::false(Uuid::isValid('not-a-uuid'));
    },

    'authentication maps a verified external subject to the internal UUID' => static function (): void {
        $internalId = Uuid::v4();
        $verifier = new class implements TokenVerifier {
            public function verify(string $token): array
            {
                Assert::same('session-token', $token);
                return ['sub' => 'user_clerk_123', 'email' => 'Person@Example.com'];
            }
        };
        $users = new class($internalId) implements UserRepository {
            public array $calls = [];
            public function __construct(private readonly string $internalId)
            {
            }
            public function findOrCreate(string $provider, string $externalId, array $claims): AuthenticatedUser
            {
                $this->calls[] = [$provider, $externalId, $claims];
                return new AuthenticatedUser(
                    $this->internalId,
                    'person@example.com',
                    'member',
                    $provider,
                    $externalId,
                );
            }
        };

        $user = (new Authentication($verifier, $users))->authenticate('Bearer session-token');
        Assert::same($internalId, $user->id);
        Assert::same('clerk', $users->calls[0][0]);
        Assert::same('user_clerk_123', $users->calls[0][1]);
        Assert::false(str_contains((string) json_encode($user->toArray()), 'user_clerk_123'));
    },

    'missing and malformed bearer credentials fail closed' => static function (): void {
        $verifier = new class implements TokenVerifier {
            public function verify(string $token): array
            {
                return ['sub' => 'user_123'];
            }
        };
        $users = new class implements UserRepository {
            public function findOrCreate(string $provider, string $externalId, array $claims): AuthenticatedUser
            {
                return new AuthenticatedUser(Uuid::v4(), null, 'member', $provider, $externalId);
            }
        };
        $authentication = new Authentication($verifier, $users);
        foreach ([null, '', 'Basic abc', 'Bearer'] as $header) {
            $error = Assert::throws(static fn () => $authentication->authenticate($header));
            Assert::same('E1100', $error->errorCode);
        }
    },

    'the account repository is lazy until a token is verified' => static function (): void {
        $verifier = new class implements TokenVerifier {
            public function verify(string $token): array
            {
                return ['sub' => 'user_123'];
            }
        };
        $repository = new class implements UserRepository {
            public function findOrCreate(string $provider, string $externalId, array $claims): AuthenticatedUser
            {
                return new AuthenticatedUser(Uuid::v4(), null, 'member', $provider, $externalId);
            }
        };
        $factoryCalls = 0;
        $factory = static function () use ($repository, &$factoryCalls): UserRepository {
            $factoryCalls++;
            return $repository;
        };
        $authentication = new Authentication($verifier, $factory);

        Assert::throws(static fn () => $authentication->authenticate('Basic nope'));
        Assert::same(0, $factoryCalls, 'an invalid Authorization header must not open the account store');
        $user = $authentication->authenticate('Bearer valid');
        Assert::same(1, $factoryCalls);
        Assert::same('user_123', $user->externalId);
    },

    'JWT parsing rejects malformed tokens and unsupported algorithms before key use' => static function (): void {
        $verifier = new ClerkJwtVerifier(
            'https://clerk.example.test',
            '',
            null,
            static fn (): array => ['keys' => []],
            0,
            1_000,
        );
        $error = Assert::throws(static fn () => $verifier->verify('not-a-jwt'));
        Assert::same('E1101', $error->errorCode);

        $segment = static fn (array $value): string => rtrim(strtr(base64_encode((string) json_encode($value)), '+/', '-_'), '=');
        $token = $segment(['alg' => 'none', 'kid' => 'key'])
            . '.' . $segment(['sub' => 'user_123', 'exp' => 2_000])
            . '.c2ln';
        $error = Assert::throws(static fn () => $verifier->verify($token));
        Assert::same('E1101', $error->errorCode);
        Assert::same('hello', ClerkJwtVerifier::base64UrlDecode('aGVsbG8'));
    },

    'authorization uses internal ownership and backend roles' => static function (): void {
        $owner = new AuthenticatedUser(Uuid::v4(), null, 'member', 'clerk', 'user_owner');
        $other = new AuthenticatedUser(Uuid::v4(), null, 'member', 'clerk', 'user_other');
        $admin = new AuthenticatedUser(Uuid::v4(), null, 'admin', 'clerk', 'user_admin');
        $authorizer = new Authorizer();

        Assert::true(Authorizer::owns($owner->id, $owner->id));
        Assert::false(Authorizer::owns($owner->id, $other->id));
        $error = Assert::throws(static fn () => $authorizer->requireOwner($owner, $other->id));
        Assert::same('E1103', $error->errorCode);
        Assert::false($authorizer->canManageAccount($owner, $other));
        Assert::true($authorizer->canManageAccount($admin, $other));
    },

    'authentication failures use their HTTP error envelope' => static function (): void {
        $response = ApiResponse::guard(static function (): array {
            throw new AuthException('E1101', 'expired');
        });
        Assert::same(401, $response['status']);
        Assert::same('E1101', json_decode($response['body'], true)['error']['code']);
    },

    'Clerk RS256 verification checks the signature and security claims' => static function (): void {
        if (!function_exists('openssl_verify') || !function_exists('openssl_pkey_get_public')) {
            return; // OpenSSL is optional in the dependency-free test runtime.
        }
        // Public, precomputed test vectors only: the fixture contains a public
        // JWK and signed tokens, never private key material or a credential.
        $vectors = json_decode(
            (string) file_get_contents(dirname(__DIR__) . '/fixtures/clerk-jwt-vectors.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        Assert::true(is_array($vectors) && isset($vectors['now'], $vectors['jwk'], $vectors['valid']));
        $jwks = static fn (): array => ['keys' => [$vectors['jwk']]];
        $verifier = new ClerkJwtVerifier(
            'https://clerk.example.test',
            '',
            'rebarcut-api',
            $jwks,
            0,
            $vectors['now'],
        );

        Assert::same('user_clerk_123', $verifier->verify($vectors['valid'])['sub']);

        // Change a claim without re-signing: signature verification must fail
        // even though the other claims remain valid.
        $parts = explode('.', $vectors['valid']);
        $payload = json_decode(ClerkJwtVerifier::base64UrlDecode($parts[1]), true, 512, JSON_THROW_ON_ERROR);
        $payload['sub'] = 'attacker';
        $parts[1] = rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');
        $error = Assert::throws(static fn () => $verifier->verify(implode('.', $parts)));
        Assert::same('E1101', $error->errorCode, 'a changed payload must fail signature verification');

        $error = Assert::throws(static fn () => $verifier->verify($vectors['wrongAudience']));
        Assert::same('E1101', $error->errorCode, 'the configured audience is enforced');
        $error = Assert::throws(static fn () => $verifier->verify($vectors['expired']));
        Assert::same('E1101', $error->errorCode, 'an expired token is rejected');

        // This token has a valid signature for its own issuer. Verify that
        // first, then prove the configured issuer rejects the same token.
        $wrongIssuer = json_decode(
            (string) file_get_contents(dirname(__DIR__) . '/fixtures/clerk-jwt-wrong-issuer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $wrongIssuerJwks = static fn (): array => ['keys' => [$wrongIssuer['jwk']]];
        $attackerVerifier = new ClerkJwtVerifier(
            'https://attacker.example',
            '',
            'rebarcut-api',
            $wrongIssuerJwks,
            0,
            $wrongIssuer['now'],
        );
        Assert::same('user_clerk_123', $attackerVerifier->verify($wrongIssuer['token'])['sub']);

        $wrongIssuerVerifier = new ClerkJwtVerifier(
            'https://clerk.example.test',
            '',
            'rebarcut-api',
            $wrongIssuerJwks,
            0,
            $wrongIssuer['now'],
        );
        $error = Assert::throws(static fn () => $wrongIssuerVerifier->verify($wrongIssuer['token']));
        Assert::same('E1101', $error->errorCode, 'the configured issuer is enforced');
    },
];
