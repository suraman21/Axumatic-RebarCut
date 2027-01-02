<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\Otp\OtpService;
use App\Auth\TokenVerifier;
use App\Models\User;
use App\Notifications\OtpNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

final class LegacyEmailMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->app->instance(TokenVerifier::class, new class implements TokenVerifier {
            public function verify(string $token): array
            {
                return $token === 'valid-legacy-token'
                    ? ['sub' => 'legacy-subject']
                    : ['sub' => 'unknown-subject'];
            }
        });
    }

    public function test_existing_legacy_identity_migrates_without_creating_another_account(): void
    {
        $user = $this->makeUser([
            'email' => null,
            'password' => null,
            'email_verified_at' => null,
        ]);
        $this->linkIdentity($user, 'clerk', 'legacy-subject');

        $this->withHeader('Authorization', 'Bearer valid-legacy-token')
            ->postJson('/auth/migrate-email', [
                'first_name' => 'Migrated',
                'email' => 'MIGRATED@example.com',
                'password' => 'a-migrated-password',
                'password_confirmation' => 'a-migrated-password',
            ])->assertAccepted()->assertJson(['verification_required' => true]);

        $user = $user->fresh();
        $this->assertSame('migrated@example.com', $user->getAttribute('email'));
        $this->assertNull($user->getAttribute('email_verified_at'));
        $this->assertTrue(Hash::check('a-migrated-password', $user->getAuthPassword()));
        $this->assertSame(1, User::query()->count());
        $this->assertSame(1, DB::table('auth_identities')->count());
        $this->assertSame(1, DB::table('email_otps')->where('purpose', OtpService::SIGNUP)->count());

        $notification = Notification::sent($user, OtpNotification::class)->first();
        $this->assertInstanceOf(OtpNotification::class, $notification);
        $this->postJson('/auth/verify-email', [
            'email' => 'migrated@example.com',
            'code' => $notification->code,
        ])->assertOk();
        $this->assertNotNull($user->fresh()->getAttribute('email_verified_at'));
    }

    public function test_migration_refuses_an_email_owned_by_another_account(): void
    {
        $legacy = $this->makeUser([
            'email' => null,
            'password' => null,
            'email_verified_at' => null,
        ]);
        $this->linkIdentity($legacy, 'clerk', 'legacy-subject');
        $this->makeUser(['email' => 'taken@example.com']);

        $this->withHeader('Authorization', 'Bearer valid-legacy-token')
            ->postJson('/auth/migrate-email', [
                'email' => 'taken@example.com',
                'password' => 'a-migrated-password',
                'password_confirmation' => 'a-migrated-password',
            ])->assertUnprocessable();

        $this->assertNull($legacy->fresh()->getAttribute('email'));
        $this->assertSame(2, User::query()->count());
        $this->assertSame(1, DB::table('auth_identities')->count());
        $this->assertSame(0, DB::table('email_otps')->count());
    }

    public function test_unknown_legacy_identity_is_never_created_or_attached(): void
    {
        $this->withHeader('Authorization', 'Bearer unknown-token')
            ->postJson('/auth/migrate-email', [
                'email' => 'nobody@example.com',
                'password' => 'a-migrated-password',
                'password_confirmation' => 'a-migrated-password',
            ])->assertUnauthorized();

        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, DB::table('auth_identities')->count());
        $this->assertSame(0, DB::table('email_otps')->count());
    }
}
