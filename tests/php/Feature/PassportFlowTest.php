<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Passport\Token;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

final class PassportFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createPassportSchema();
        $this->app['config']->set('passport.private_key', (string) file_get_contents(dirname(__DIR__, 2).'/fixtures/passport-test-private.key'));
        $this->app['config']->set('passport.public_key', (string) file_get_contents(dirname(__DIR__, 2).'/fixtures/passport-test-public.key'));
    }

    public function test_only_the_reviewed_oauth_routes_are_exposed(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())->map(static fn ($route): string => $route->uri())->all();
        foreach (['oauth/authorize', 'oauth/token', 'oauth/tokens', 'api/oauth/tokens', 'api/oauth/revoke'] as $uri) {
            $this->assertContains($uri, $uris);
        }
        foreach (['oauth/clients', 'oauth/device', 'oauth/personal-access-tokens', 'oauth/token/refresh'] as $uri) {
            $this->assertNotContains($uri, $uris);
        }
    }

    public function test_confidential_client_secret_is_hashed_and_hidden(): void
    {
        $client = $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient(
            'Confidential test client',
            ['https://example.test/oauth/callback'],
            true,
        );
        $plainSecret = $client->plainSecret;
        $storedSecret = $client->getRawOriginal('secret');

        $this->assertIsString($plainSecret);
        $this->assertIsString($storedSecret);
        $this->assertNotSame($plainSecret, $storedSecret);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check($plainSecret, $storedSecret));
        $this->assertArrayNotHasKey('secret', $client->toArray());

        $bridge = $this->app->make(\Laravel\Passport\Bridge\ClientRepository::class);
        $this->assertTrue($bridge->validateClient($client->getKey(), $plainSecret, 'authorization_code'));
        $this->assertFalse($bridge->validateClient($client->getKey(), 'wrong-secret', 'authorization_code'));
    }

    public function test_pkce_code_flow_issues_scoped_token_and_revokes_it_immediately(): void
    {
        $client = $this->makeClient();
        $user = $this->makeUser();
        $verifier = 'test-verifier-abcdefghijklmnopqrstuvwxyz-ABCDEFGHIJKLMNOPQRSTUVWXYZ-0123456789';
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $redirect = 'axumatic://oauth/callback';

        $this->actingAs($user, 'web');
        $authorization = $this->get('/oauth/authorize?'.http_build_query([
            'client_id' => $client->getKey(),
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'workspace tokens:manage',
            'state' => 'state-123',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]));
        $authorization->assertOk();
        $authToken = $this->app['session.store']->get('authToken');
        $this->assertIsString($authToken);

        $approved = $this->post('/oauth/authorize', ['auth_token' => $authToken]);
        $approved->assertRedirect();
        $location = (string) $approved->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $callback);
        $this->assertSame('state-123', $callback['state'] ?? null);
        $this->assertNotEmpty($callback['code'] ?? null);

        $issued = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client->getKey(),
            'redirect_uri' => $redirect,
            'code' => $callback['code'],
            'code_verifier' => $verifier,
        ]);
        $issued->assertOk()->assertJsonStructure(['access_token', 'refresh_token', 'token_type', 'expires_in']);
        $payload = $issued->json();
        $token = Token::query()->firstOrFail();
        $this->assertEqualsCanonicalizing(['workspace', 'tokens:manage'], $token->scopes);

        $headers = ['Authorization' => 'Bearer '.$payload['access_token']];
        $listed = $this->getJson('/api/oauth/tokens', $headers);
        $listed->assertOk();
        $tokenId = $token->getKey();

        $this->deleteJson('/api/oauth/tokens/'.$tokenId, [], $headers)->assertNoContent();
        $this->assertTrue((bool) Token::query()->firstOrFail()->revoked);
        // Laravel's test application reuses its guard between requests. A normal
        // PHP request creates a fresh guard; clear it to test that same boundary.
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/oauth/tokens', $headers)->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/uploads', $headers)->assertUnauthorized();
    }

    public function test_refresh_grant_rotates_tokens_and_cannot_escalate_scopes(): void
    {
        $client = $this->makeClient();
        $user = $this->makeUser();
        $verifier = 'refresh-verifier-abcdefghijklmnopqrstuvwxyz-ABCDEFGHIJKLMNOPQRSTUVWXYZ-0123456789';
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $redirect = 'axumatic://oauth/callback';

        $this->actingAs($user, 'web');
        $this->get('/oauth/authorize?'.http_build_query([
            'client_id' => $client->getKey(),
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'workspace tokens:manage',
            'state' => 'refresh-state',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]))->assertOk();
        $approved = $this->post('/oauth/authorize', [
            'auth_token' => $this->app['session.store']->get('authToken'),
        ]);
        $approved->assertRedirect();
        parse_str((string) parse_url($approved->headers->get('Location'), PHP_URL_QUERY), $callback);

        $issued = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client->getKey(),
            'redirect_uri' => $redirect,
            'code' => $callback['code'],
            'code_verifier' => $verifier,
        ])->assertOk();
        $original = $issued->json();
        $originalToken = Token::query()->firstOrFail();
        $originalTokenId = $originalToken->getKey();

        $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $client->getKey(),
            'refresh_token' => $original['refresh_token'],
            'scope' => 'workspace tokens:manage administrator',
        ])->assertStatus(400)->assertJson(['error' => 'invalid_scope']);
        $this->assertFalse((bool) $originalToken->fresh()->revoked);

        $refreshed = $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $client->getKey(),
            'refresh_token' => $original['refresh_token'],
        ])->assertOk();
        $this->assertTrue((bool) $originalToken->fresh()->revoked);
        $newToken = Token::query()->whereKeyNot($originalTokenId)->firstOrFail();
        $this->assertEqualsCanonicalizing(['workspace', 'tokens:manage'], $newToken->scopes);

        // Reusing the rotated refresh token must fail even though its encrypted
        // payload and signature are still well formed.
        $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $client->getKey(),
            'refresh_token' => $original['refresh_token'],
        ])->assertStatus(400)->assertJson(['error' => 'invalid_grant']);

        $this->app['auth']->forgetGuards();
        $headers = ['Authorization' => 'Bearer '.$refreshed->json('access_token')];
        $this->getJson('/api/oauth/tokens', $headers)->assertOk();
        $this->postJson('/api/oauth/revoke', [], $headers)->assertNoContent();
        $this->assertTrue((bool) $newToken->fresh()->revoked);
        $this->assertTrue((bool) $newToken->fresh()->refreshToken->revoked);
    }

    public function test_plain_pkce_and_unsupported_grants_are_rejected(): void
    {
        $client = $this->makeClient();
        $this->actingAs($this->makeUser(), 'web');
        $this->get('/oauth/authorize?'.http_build_query([
            'client_id' => $client->getKey(),
            'redirect_uri' => 'axumatic://oauth/callback',
            'response_type' => 'code',
            'state' => 'state-123',
            'code_challenge' => str_repeat('a', 43),
            'code_challenge_method' => 'plain',
        ]))->assertStatus(400);

        $this->postJson('/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $client->getKey(),
            'client_secret' => 'not-needed',
        ])->assertStatus(400)->assertJson(['error' => 'unsupported_grant_type']);

        $this->getJson('/api/uploads', ['Authorization' => 'Bearer not-a-valid-jwt'])
            ->assertUnauthorized();
    }

    public function test_invalid_bearer_response_and_logs_do_not_disclose_credentials(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'axumatic-log-');
        $this->app['config']->set('logging.default', 'single');
        $this->app['config']->set('logging.channels.single.path', $log);
        $invalid = 'invalid-bearer-value-that-must-not-be-logged';

        try {
            $response = $this->getJson('/api/uploads', ['Authorization' => 'Bearer '.$invalid]);
            $response->assertUnauthorized();
            $this->assertStringNotContainsString($invalid, $response->getContent());
            $this->assertStringNotContainsString('PRIVATE KEY', $response->getContent());
            $contents = is_file($log) ? (string) file_get_contents($log) : '';
            $this->assertStringNotContainsString($invalid, $contents);
            $this->assertStringNotContainsString('PRIVATE KEY', $contents);
        } finally {
            @unlink($log);
        }
    }

    public function test_token_management_cannot_revoke_another_users_token(): void
    {
        $client = $this->makeClient();
        $user = $this->makeUser(['email' => 'owner@example.com']);
        $other = $this->makeUser(['email' => 'other@example.com']);
        $otherToken = Token::query()->create([
            'id' => str_repeat('a', 80),
            'user_id' => $other->getAuthIdentifier(),
            'client_id' => $client->getKey(),
            'name' => 'Other device',
            'scopes' => ['workspace'],
            'revoked' => false,
            'expires_at' => now()->addHour(),
        ]);

        Passport::actingAs($user, ['tokens:manage']);
        $this->deleteJson('/api/oauth/tokens/'.$otherToken->getKey(), [], [
            'Authorization' => 'Bearer test-token',
        ])->assertNotFound();
        $this->assertFalse((bool) $otherToken->fresh()->revoked);
    }

    public function test_token_endpoint_is_rate_limited(): void
    {
        $client = $this->makeClient();
        $payload = [
            'grant_type' => 'client_credentials',
            'client_id' => $client->getKey(),
            'client_secret' => 'not-needed',
        ];
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->postJson('/oauth/token', $payload)->assertStatus(400);
        }
        $this->postJson('/oauth/token', $payload)->assertStatus(429);
    }

    private function makeClient(): Client
    {
        return $this->app->make(ClientRepository::class)->createAuthorizationCodeGrantClient(
            'Test Android',
            ['axumatic://oauth/callback'],
            false,
        );
    }

    private function createPassportSchema(): void
    {
        Schema::create('oauth_clients', function (Blueprint $table): void {
            $table->char('id', 36)->primary();
            $table->string('owner_type')->nullable();
            $table->binary('owner_id', 16)->nullable();
            $table->string('name');
            $table->string('secret')->nullable();
            $table->string('provider')->nullable();
            $table->text('redirect_uris');
            $table->text('grant_types');
            $table->boolean('revoked')->default(false);
            $table->timestamps();
        });
        Schema::create('oauth_auth_codes', function (Blueprint $table): void {
            $table->char('id', 80)->primary();
            $table->binary('user_id', 16);
            $table->char('client_id', 36);
            $table->text('scopes')->nullable();
            $table->boolean('revoked');
            $table->dateTime('expires_at')->nullable();
        });
        Schema::create('oauth_access_tokens', function (Blueprint $table): void {
            $table->char('id', 80)->primary();
            $table->binary('user_id', 16)->nullable();
            $table->char('client_id', 36);
            $table->string('name')->nullable();
            $table->text('scopes')->nullable();
            $table->boolean('revoked');
            $table->timestamps();
            $table->dateTime('expires_at')->nullable();
        });
        Schema::create('oauth_refresh_tokens', function (Blueprint $table): void {
            $table->char('id', 80)->primary();
            $table->char('access_token_id', 80);
            $table->boolean('revoked');
            $table->dateTime('expires_at')->nullable();
        });
    }
}
