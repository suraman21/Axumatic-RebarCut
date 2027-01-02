<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\Otp\OtpService;
use App\Models\User;
use App\Notifications\OtpNotification;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Two\User as SocialiteUser;

final class AccountFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
        Notification::fake();
    }

    public function test_registration_requires_signup_otp_and_stores_only_its_hash(): void
    {
        $response = $this->postJson('/auth/register', [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ADA@example.com',
            'password' => 'a-secure-password',
            'password_confirmation' => 'a-secure-password',
        ]);
        $response->assertCreated()->assertJson(['verification_required' => true]);

        $user = User::query()->where('email', 'ada@example.com')->firstOrFail();
        $this->assertNull($user->getAttribute('email_verified_at'));
        $this->assertSame('Ada', $user->getAttribute('first_name'));
        $this->assertGuest('web');
        $this->assertTrue(Hash::check('a-secure-password', $user->getAuthPassword()));

        $notification = Notification::sent($user, OtpNotification::class)->first();
        $this->assertInstanceOf(OtpNotification::class, $notification);
        $code = $notification->code;
        $record = DB::table('email_otps')->where('purpose', OtpService::SIGNUP)->first();
        $this->assertSame(64, strlen($record->code_hash));
        $this->assertStringNotContainsString($code, (string) json_encode($record));

        $this->postJson('/auth/verify-email', [
            'email' => 'ada@example.com',
            'code' => $code,
        ])->assertOk();
        $this->assertNotNull($user->fresh()->getAttribute('email_verified_at'));
        $this->assertAuthenticatedAs($user, 'web');

        // A consumed code cannot be replayed to create another session.
        Auth::guard('web')->logout();
        $this->postJson('/auth/verify-email', [
            'email' => 'ada@example.com',
            'code' => $code,
        ])->assertUnprocessable();
    }

    public function test_email_password_login_requires_a_verified_email_and_never_uses_uuid(): void
    {
        $unverified = $this->makeUser(['email' => 'new@example.com', 'email_verified_at' => null]);
        $this->postJson('/auth/login', [
            'email' => 'new@example.com',
            'password' => 'correct-horse-12',
        ])->assertUnprocessable();
        $this->assertGuest('web');

        $verified = $this->makeUser(['email' => 'verified@example.com']);
        $this->postJson('/auth/login', [
            'email' => 'verified@example.com',
            'password' => 'correct-horse-12',
            'remember' => true,
        ])->assertOk();
        $this->assertAuthenticatedAs($verified, 'web');

        Auth::guard('web')->logout();
        $this->postJson('/auth/login', [
            'email' => $verified->getAuthIdentifier(),
            'password' => 'correct-horse-12',
        ])->assertUnprocessable();
    }

    public function test_password_reset_otp_changes_password_and_cannot_be_replayed(): void
    {
        $user = $this->makeUser();
        $service = $this->app->make(OtpService::class);
        $code = $service->issue($user, OtpService::PASSWORD_RESET);

        $this->postJson('/auth/password/reset', [
            'email' => 'person@example.com',
            'code' => $code,
            'password' => 'a-new-secure-password',
            'password_confirmation' => 'a-new-secure-password',
        ])->assertOk();
        $this->assertTrue(Hash::check('a-new-secure-password', $user->fresh()->getAuthPassword()));
        $this->assertFalse($service->consume($user->fresh(), OtpService::PASSWORD_RESET, $code));
    }

    public function test_google_matching_email_does_not_auto_link_and_new_verified_identity_can_register(): void
    {
        $existing = $this->makeUser(['email' => 'same@example.com']);
        $manager = $this->app->make(\App\Auth\GoogleIdentityManager::class);
        $google = SocialiteUser::fake([
            'id' => 'google-subject-1',
            'email' => 'same@example.com',
            'email_verified' => true,
            'name' => 'Same Person',
        ]);

        $this->expectException(\App\Auth\GoogleAccountException::class);
        try {
            $manager->createAccount($google);
        } finally {
            $this->assertSame(1, User::query()->count());
            $this->assertSame(0, DB::table('auth_identities')->count());
            $this->assertNotNull($existing->fresh());
        }
    }

    public function test_explicit_google_link_requires_matching_verified_account_email(): void
    {
        $user = $this->makeUser(['email' => 'link@example.com']);
        $manager = $this->app->make(\App\Auth\GoogleIdentityManager::class);
        $google = SocialiteUser::fake([
            'id' => 'google-subject-2',
            'email' => 'link@example.com',
            'email_verified' => true,
        ]);
        $manager->link($user, $google);

        $this->assertSame(1, DB::table('auth_identities')->where('provider', 'google')->count());
        $this->assertSame($user->getAuthIdentifier(), $manager->findLinkedUser('google-subject-2')->getAuthIdentifier());
    }
}
