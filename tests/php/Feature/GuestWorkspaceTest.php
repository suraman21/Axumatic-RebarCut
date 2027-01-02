<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\GuestToken;
use App\Auth\Uuid;
use App\Http\Middleware\AuthenticateProjectRequest;
use App\Job\ResultValidator;
use App\Models\User;
use App\Storage\FileStore;
use App\Support\SchedulesApiFactory;
use Illuminate\Http\UploadedFile;
use Tests\Support\FakeBbsReader;
use function Tests\Support\fixture;

require_once dirname(__DIR__).'/Support/Fakes.php';

final class GuestWorkspaceTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/axumatic-guest-'.bin2hex(random_bytes(8));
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

    public function test_browser_without_an_account_gets_a_private_workspace(): void
    {
        $first = $this->getJson('/api/uploads')
            ->assertOk()
            ->assertJsonCount(0, 'data.uploads');

        $ownerId = $this->app['session.store']->get(AuthenticateProjectRequest::GUEST_SESSION_KEY);
        $this->assertIsString($ownerId);
        $this->assertTrue(Uuid::isValid($ownerId));
        $this->assertNotNull(collect($first->headers->getCookies())
            ->first(static fn ($cookie): bool => $cookie->getName() === 'XSRF-TOKEN'));

        $this->getJson('/api/uploads')->assertOk();
        $this->assertSame($ownerId, $this->app['session.store']->get(AuthenticateProjectRequest::GUEST_SESSION_KEY));
        $this->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user', null);
        $this->assertSame(0, User::query()->count());
    }

    public function test_csrf_bootstrap_prepares_the_same_private_browser_workspace(): void
    {
        $response = $this->getJson('/api/csrf')
            ->assertOk()
            ->assertJsonPath('data.ready', true);

        $this->assertNotNull(collect($response->headers->getCookies())
            ->first(static fn ($cookie): bool => $cookie->getName() === 'XSRF-TOKEN'));
        $this->assertTrue(Uuid::isValid((string) $this->app['session.store']->get(
            AuthenticateProjectRequest::GUEST_SESSION_KEY,
        )));
        $this->assertSame(0, User::query()->count());
    }

    public function test_browser_guest_cannot_read_another_workspaces_schedule(): void
    {
        $otherOwner = Uuid::v4();
        $otherUpload = $this->makeUpload($otherOwner, 'private.csv', "diameter,length,quantity\n16,1800,1\n");

        $this->withSession([AuthenticateProjectRequest::GUEST_SESSION_KEY => Uuid::v4()]);
        $this->getJson('/api/optimisations?upload_id='.$otherUpload['id'])
            ->assertNotFound()
            ->assertJson(['error' => ['code' => 'E1005']]);
    }

    public function test_browser_guest_can_upload_and_list_own_schedule_without_an_account(): void
    {
        $reader = new FakeBbsReader(
            ['format' => 'csv', 'sheets' => [['index' => 0, 'name' => 'Sheet1']]],
            fixture('parsed.json'),
        );
        $this->app->instance(SchedulesApiFactory::class, new SchedulesApiFactory($reader));

        $file = UploadedFile::fake()->createWithContent(
            'guest.csv',
            "diameter,length,quantity\n12,1200,2\n",
        );

        $response = $this->post('/api/uploads', ['file' => $file]);
        $response->assertCreated();
        $uploadId = $response->json('data.upload.id');
        $this->assertIsString($uploadId);

        $this->getJson('/api/uploads')
            ->assertOk()
            ->assertJsonPath('data.uploads.0.id', $uploadId);
        $this->assertSame(0, User::query()->count());
    }

    public function test_browser_guest_can_download_own_exports_but_not_another_workspaces_plan(): void
    {
        $ownerId = Uuid::v4();
        $upload = $this->makeUpload($ownerId, 'exports.csv', "diameter,length,quantity\n12,1200,2\n");
        $plan = $this->makePlan($ownerId, $upload);
        $this->withSession([AuthenticateProjectRequest::GUEST_SESSION_KEY => $ownerId]);

        foreach ([
            'csv' => 'text/csv',
            'pdf' => 'application/pdf',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ] as $extension => $contentType) {
            $response = $this->get('/api/optimisations/'.$plan['id'].'/export.'.$extension);
            $response->assertOk();
            $this->assertStringStartsWith($contentType, (string) $response->headers->get('Content-Type'));
            $this->assertNotSame('', $response->getContent());
        }

        $this->withSession([AuthenticateProjectRequest::GUEST_SESSION_KEY => Uuid::v4()]);
        $this->get('/api/optimisations/'.$plan['id'].'/export.csv')
            ->assertNotFound()
            ->assertJson(['error' => ['code' => 'E1006']]);
    }

    public function test_mobile_guest_token_reuses_only_its_own_workspace_without_creating_a_user(): void
    {
        $token = 'guest_'.str_repeat('a', 64);
        $otherToken = 'guest_'.str_repeat('b', 64);
        $ownerId = GuestToken::ownerId($token, (string) config('app.key'));
        $ownUpload = $this->makeUpload($ownerId, 'own.csv', "diameter,length,quantity\n12,1200,2\n");
        $this->makeUpload(Uuid::v4(), 'other.csv', "diameter,length,quantity\n16,1800,1\n");

        $response = $this->getJson('/api/uploads', ['Authorization' => 'Bearer '.$token])
            ->assertOk();
        $this->assertSame([$ownUpload['id']], array_column($response->json('data.uploads'), 'id'));

        $this->getJson('/api/uploads', ['Authorization' => 'Bearer '.$otherToken])
            ->assertOk()
            ->assertJsonCount(0, 'data.uploads');
        $this->assertSame(0, User::query()->count());
    }

    public function test_malformed_guest_token_is_rejected_without_session_fallback(): void
    {
        $this->withSession([AuthenticateProjectRequest::GUEST_SESSION_KEY => Uuid::v4()]);

        $this->getJson('/api/uploads', ['Authorization' => 'Bearer guest_not-valid'])
            ->assertUnauthorized()
            ->assertJson(['error' => ['code' => 'E1101']]);
    }

    public function test_retired_sign_in_sign_up_and_account_pages_go_to_the_workspace(): void
    {
        foreach (['/sign-in', '/sign-up', '/account', '/auth/sign-in', '/auth/login', '/auth/sign-up'] as $uri) {
            $this->get($uri)->assertRedirect('/app');
        }
    }

    public function test_request_without_a_session_fails_closed_instead_of_changing_owner(): void
    {
        $request = \Illuminate\Http\Request::create('/api/uploads', 'GET');
        $response = (new AuthenticateProjectRequest())->handle(
            $request,
            static fn () => response('This must not run without a workspace identity.'),
        );

        $this->assertSame(503, $response->getStatusCode());
        $this->assertFalse($request->attributes->has('project_owner_id'));
    }

    /** @param array<string,mixed> $upload @return array<string,mixed> */
    private function makePlan(string $ownerId, array $upload): array
    {
        $job = fixture('job-12m.json');
        $summary = (new ResultValidator())->validate($job, fixture('engine-12m.json'))->toArray();

        return (new FileStore($this->storage))->savePlan([
            'upload_id' => $upload['id'],
            'user_id' => $ownerId,
            'filename' => $upload['filename'],
            'fingerprint' => 'guest-export-test',
            'params' => [
                'stock_len_mm' => (int) $job['stock_len_mm'],
                'kerf_mm' => (int) $job['kerf_mm'],
                'trim_mm' => (int) $job['trim_mm'],
                'min_reusable_offcut_mm' => (int) $job['min_reusable_offcut_mm'],
            ],
            'preview' => $summary['preview'] ?? [],
            'summary' => $summary,
        ]);
    }

    /** @return array<string,mixed> */
    private function makeUpload(string $ownerId, string $filename, string $contents): array
    {
        $source = $this->storage.'/'.bin2hex(random_bytes(6)).'.csv';
        file_put_contents($source, $contents);
        $store = new FileStore($this->storage);

        return $store->createUpload(
            $source,
            $filename,
            (string) hash_file('sha256', $source),
            ['user_id' => $ownerId],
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
