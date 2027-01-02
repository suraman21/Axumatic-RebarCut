<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\Otp\OtpService;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class OtpServiceTest extends TestCase
{
    public function test_expiry_and_purpose_are_enforced(): void
    {
        $user = $this->makeUser();
        $service = $this->app->make(OtpService::class);
        $signup = $service->issue($user, OtpService::SIGNUP);
        $reset = $service->issue($user, OtpService::PASSWORD_RESET);

        $this->assertFalse($service->consume($user, OtpService::SIGNUP, $reset));
        Carbon::setTestNow(now()->addMinutes(11));
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(11));
        $this->assertFalse($service->consume($user->fresh(), OtpService::SIGNUP, $signup));
        $this->assertFalse($service->consume($user->fresh(), OtpService::PASSWORD_RESET, $reset));
    }

    public function test_resend_replaces_the_old_code_and_consumption_is_single_use(): void
    {
        $user = $this->makeUser();
        $service = $this->app->make(OtpService::class);
        $old = $service->issue($user, OtpService::SIGNUP);
        $new = $service->issue($user, OtpService::SIGNUP);

        // A random resend can rarely generate the same digits; when it does,
        // the single current row is still the only valid challenge.
        if ($old !== $new) {
            $this->assertFalse($service->consume($user, OtpService::SIGNUP, $old));
        }
        $this->assertTrue($service->consume($user->fresh(), OtpService::SIGNUP, $new));
        $this->assertFalse($service->consume($user->fresh(), OtpService::SIGNUP, $new));
        $this->assertSame(1, DB::table('email_otps')->count());
        $this->assertNotNull(DB::table('email_otps')->first()->consumed_at);
    }

    public function test_reset_cannot_be_issued_for_an_unverified_email(): void
    {
        $user = $this->makeUser(['email_verified_at' => null]);
        $this->expectException(InvalidArgumentException::class);
        $this->app->make(OtpService::class)->issue($user, OtpService::PASSWORD_RESET);
    }

    public function test_session_guard_restores_a_binary_user_identifier(): void
    {
        $user = $this->makeUser(['email' => 'session@example.com']);
        $guard = \Illuminate\Support\Facades\Auth::guard('web');
        $request = \Illuminate\Http\Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        $guard->setRequest($request);
        $guard->login($user, false);
        $guard->forgetUser();

        $restored = $guard->user();
        $this->assertInstanceOf(User::class, $restored);
        $this->assertSame($user->getAuthIdentifier(), $restored->getAuthIdentifier());
    }

    public function test_binary_user_keys_work_for_scalar_list_and_model_save_paths(): void
    {
        $user = $this->makeUser(['email' => 'binary@example.com']);
        $other = $this->makeUser(['email' => 'other@example.com']);
        $id = $user->getAuthIdentifier();
        $bytes = \App\Auth\Uuid::toBytes($id);

        $this->assertSame($bytes, $user->getKey());
        $this->assertSame($id, User::query()->whereKey($id)->firstOrFail()->getAuthIdentifier());
        $this->assertSame($id, User::query()->whereKey([$id])->firstOrFail()->getAuthIdentifier());
        $this->assertSame($id, User::query()->whereIn('id', [$id])->firstOrFail()->getAuthIdentifier());
        $this->assertSame($other->getAuthIdentifier(), User::query()->whereKeyNot([$id])->firstOrFail()->getAuthIdentifier());

        $provider = new \App\Auth\LegacyUserProvider($this->app['hash'], User::class);
        $this->assertSame($id, $provider->retrieveById($id)->getAuthIdentifier());
        $this->assertSame($id, $provider->retrieveById($bytes)->getAuthIdentifier());

        $this->assertNull($user->getRememberToken());
        $user->setRememberToken('must-not-be-stored');
        $this->assertNull($user->getRememberToken());
        $this->assertArrayNotHasKey('', $user->getAttributes());

        $user->forceFill(['first_name' => 'Changed'])->save();
        $this->assertSame($bytes, $user->fresh()->getKey());
        $this->assertSame('Changed', $user->fresh()->getAttribute('first_name'));
    }
}
