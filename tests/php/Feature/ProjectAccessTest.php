<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\AuthException;
use App\Auth\TokenVerifier;
use App\Storage\FileStore;
use Laravel\Passport\Passport;

final class ProjectAccessTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/axumatic-project-'.bin2hex(random_bytes(8));
        if (!mkdir($this->storage, 0700, true) && !is_dir($this->storage)) {
            throw new \RuntimeException('Could not create test storage.');
        }
        putenv('STORAGE_PATH='.$this->storage);
        $_ENV['STORAGE_PATH'] = $this->storage;
        $_SERVER['STORAGE_PATH'] = $this->storage;
    }

    protected function tearDown(): void
    {
        putenv('STORAGE_PATH');
        unset($_ENV['STORAGE_PATH'], $_SERVER['STORAGE_PATH']);
        $this->removeDirectory($this->storage);
        parent::tearDown();
    }

    public function test_verified_web_session_sees_only_its_own_uploads(): void
    {
        $user = $this->makeUser(['email' => 'owner@example.com']);
        $other = $this->makeUser(['email' => 'other@example.com']);
        $own = $this->makeUpload($user, 'own.csv', "diameter,length,quantity\n12,1200,2\n");
        $otherUpload = $this->makeUpload($other, 'other.csv', "diameter,length,quantity\n16,1800,1\n");

        $this->actingAs($user, 'web');
        $response = $this->getJson('/api/uploads')->assertOk();

        $this->assertSame([$own['id']], array_column($response->json('data.uploads'), 'id'));
        $this->assertSame('own.csv', $response->json('data.uploads.0.filename'));

        $this->getJson('/api/optimisations?upload_id='.$otherUpload['id'])
            ->assertNotFound()
            ->assertJson(['error' => ['code' => 'E1005']]);
    }

    public function test_bearer_requires_workspace_scope_and_never_uses_web_identity(): void
    {
        $user = $this->makeUser();
        $this->makeUpload($user, 'private.csv', "diameter,length,quantity\n12,1200,2\n");

        Passport::actingAs($user, ['tokens:manage']);
        $this->getJson('/api/uploads', ['Authorization' => 'Bearer test-token'])
            ->assertForbidden();

        // A fresh guard identity with the required scope can use the same route.
        $this->app['auth']->forgetGuards();
        Passport::actingAs($user, ['workspace']);
        $this->getJson('/api/uploads', ['Authorization' => 'Bearer test-token'])
            ->assertOk()
            ->assertJsonCount(1, 'data.uploads');
    }

    public function test_unverified_web_session_cannot_access_projects(): void
    {
        $user = $this->makeUser(['email_verified_at' => null]);
        $this->actingAs($user, 'web');

        $this->get('/api/uploads')->assertRedirect('/app');
    }

    public function test_session_write_without_csrf_is_rejected_but_bearer_is_not_bridged_to_csrf(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user, 'web');
        // PreventRequestForgery skips unit tests by default. Production mode
        // makes this request exercise the real middleware rather than a test
        // shortcut.
        $this->app['env'] = 'production';
        $this->postJson('/api/uploads', [])->assertStatus(419);

        $this->app['auth']->forgetGuards();
        Passport::actingAs($user, ['workspace']);
        $this->postJson('/api/uploads', [], ['Authorization' => 'Bearer test-token'])
            ->assertStatus(422)
            ->assertJson(['error' => ['code' => 'E1001']]);
    }

    public function test_existing_clerk_bearer_keeps_legacy_owner_access_without_using_web_identity(): void
    {
        $user = $this->makeUser(['email' => 'clerk-owner@example.com']);
        $other = $this->makeUser(['email' => 'browser-other@example.com']);
        $this->linkIdentity($user, 'clerk', 'clerk-subject');
        $own = $this->makeUpload($user, 'clerk.csv', "diameter,length,quantity\n12,1200,2\n");
        $this->makeUpload($other, 'other.csv', "diameter,length,quantity\n16,1800,1\n");

        $this->app->bind(TokenVerifier::class, static function (): TokenVerifier {
            return new class implements TokenVerifier {
                public function verify(string $token): array
                {
                    if ($token !== 'clerk-token') {
                        throw new AuthException('E1101', 'Invalid test token.');
                    }

                    return ['sub' => 'clerk-subject', 'email' => 'clerk-owner@example.com'];
                }
            };
        });
        // A different browser identity must not be used when a Bearer header is
        // present, even if the legacy Clerk identity is valid.
        $this->actingAs($other, 'web');

        $response = $this->getJson('/api/uploads', ['Authorization' => 'Bearer clerk-token'])
            ->assertOk();
        $this->assertSame([$own['id']], array_column($response->json('data.uploads'), 'id'));
    }

    public function test_invalid_bearer_never_falls_back_to_the_web_session(): void
    {
        $user = $this->makeUser();
        $this->makeUpload($user, 'private.csv', "diameter,length,quantity\n12,1200,2\n");
        $this->actingAs($user, 'web');
        $this->app->bind(TokenVerifier::class, static function (): TokenVerifier {
            return new class implements TokenVerifier {
                public function verify(string $token): array
                {
                    throw new AuthException('E1101', 'Invalid test token.');
                }
            };
        });

        $this->getJson('/api/uploads', ['Authorization' => 'Bearer invalid-token'])
            ->assertUnauthorized()
            ->assertJson(['error' => ['code' => 'E1101']]);
    }

    /** @return array<string,mixed> */
    private function makeUpload(\App\Models\User $user, string $filename, string $contents): array
    {
        $source = $this->storage.'/'.bin2hex(random_bytes(6)).'.csv';
        file_put_contents($source, $contents);
        $store = new FileStore($this->storage);

        return $store->createUpload(
            $source,
            $filename,
            (string) hash_file('sha256', $source),
            ['user_id' => $user->getAuthIdentifier()],
        );
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $items = scandir($directory) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $directory.'/'.$item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($directory);
    }
}
