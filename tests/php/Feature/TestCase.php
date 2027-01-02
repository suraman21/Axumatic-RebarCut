<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\Uuid;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $root = dirname(__DIR__, 3);
        $environment = [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_KEY' => 'base64:MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=',
            'APP_URL' => 'http://localhost',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
            'BCRYPT_ROUNDS' => '4',
            'GOOGLE_CLIENT_ID' => 'test-client',
            'GOOGLE_CLIENT_SECRET' => 'test-secret',
            'GOOGLE_REDIRECT_URI' => 'http://localhost/auth/google/callback',
            'CLERK_ISSUER' => 'https://clerk.example.test',
            'CLERK_JWKS_URL' => 'https://clerk.example.test/.well-known/jwks.json',
        ];
        foreach ($environment as $key => $value) {
            putenv($key.'='.$value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        $app = require $root.'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        // PHP-WASM 8.5 crashes in usleep(); failed-login timing must not sleep
        // in this isolated sandbox. Production keeps Laravel's normal timebox.
        $app['config']->set('auth.timebox_duration', 0);

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        \Carbon\CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function createSchema(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->binary('id', 16)->primary();
            $table->string('email', 190)->nullable()->unique();
            $table->string('password_hash', 255)->nullable();
            $table->dateTime('email_verified_at')->nullable();
            $table->string('first_name', 100)->nullable();
            $table->string('last_name', 100)->nullable();
            $table->string('role', 20)->default('member');
            $table->timestamps();
        });
        Schema::create('auth_identities', function (Blueprint $table): void {
            $table->binary('id', 16)->primary();
            $table->binary('user_id', 16);
            $table->string('provider', 32);
            $table->binary('external_id', 191);
            $table->dateTime('created_at');
            $table->unique(['provider', 'external_id']);
            $table->unique(['user_id', 'provider']);
        });
        Schema::create('email_otps', function (Blueprint $table): void {
            $table->binary('user_id', 16);
            $table->string('purpose', 32);
            $table->string('email', 190);
            $table->char('code_hash', 64);
            $table->dateTime('expires_at');
            $table->dateTime('consumed_at')->nullable();
            $table->dateTime('created_at');
            $table->primary(['user_id', 'purpose']);
        });
        DB::statement('PRAGMA foreign_keys = ON');
    }

    protected function makeUser(array $overrides = []): User
    {
        $user = new User;
        $user->forceFill(array_merge([
            'id' => Uuid::v4(),
            'email' => 'person@example.com',
            'password' => Hash::make('correct-horse-12'),
            'email_verified_at' => now(),
            'first_name' => 'Test',
            'last_name' => 'Person',
            'role' => 'member',
        ], $overrides));
        $user->save();

        return $user;
    }

    protected function linkIdentity(User $user, string $provider, string $externalId): void
    {
        DB::table('auth_identities')->insert([
            'id' => Uuid::toBytes(Uuid::v4()),
            'user_id' => Uuid::toBytes($user->getAuthIdentifier()),
            'provider' => $provider,
            'external_id' => $externalId,
            'created_at' => now(),
        ]);
    }
}
