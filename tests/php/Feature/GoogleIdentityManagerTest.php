<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Auth\GoogleAccountException;
use App\Auth\GoogleIdentityManager;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Two\User as SocialiteUser;

final class GoogleIdentityManagerTest extends TestCase
{
    public function test_new_verified_google_identity_creates_only_a_new_account(): void
    {
        $manager = $this->app->make(GoogleIdentityManager::class);
        $google = SocialiteUser::fake([
            'id' => 'google-new-subject',
            'email' => 'NEW@example.com',
            'email_verified' => true,
            'given_name' => 'New',
            'family_name' => 'Person',
        ]);

        $user = $manager->createAccount($google);
        $this->assertSame('new@example.com', $user->getAttribute('email'));
        $this->assertNotNull($user->getAttribute('email_verified_at'));
        $this->assertNull($user->getAuthPassword());
        $this->assertSame(16, strlen($user->getKey()));
        $this->assertSame(1, User::query()->count());
        $this->assertSame(1, DB::table('auth_identities')->where('provider', 'google')->count());
        $this->assertSame($user->getAuthIdentifier(), $manager->findLinkedUser('google-new-subject')->getAuthIdentifier());
    }

    public function test_unverified_google_email_is_rejected_without_writes(): void
    {
        $manager = $this->app->make(GoogleIdentityManager::class);
        $google = SocialiteUser::fake([
            'id' => 'google-unverified-subject',
            'email' => 'unverified@example.com',
            'email_verified' => false,
        ]);

        try {
            $manager->createAccount($google);
            $this->fail('An unverified Google email was accepted.');
        } catch (GoogleAccountException) {
            $this->assertSame(0, User::query()->count());
            $this->assertSame(0, DB::table('auth_identities')->count());
        }
    }

    public function test_claims_are_validated_even_for_an_existing_identity(): void
    {
        $user = $this->makeUser();
        $this->linkIdentity($user, 'google', 'google-existing-subject');
        $manager = $this->app->make(GoogleIdentityManager::class);
        $google = SocialiteUser::fake([
            'id' => 'google-existing-subject',
            'email' => 'person@example.com',
            'email_verified' => false,
        ]);

        $this->expectException(GoogleAccountException::class);
        $manager->validate($google);
    }

    public function test_explicit_link_rejects_a_different_email_or_unverified_account(): void
    {
        $user = $this->makeUser(['email' => 'right@example.com']);
        $manager = $this->app->make(GoogleIdentityManager::class);
        $wrong = SocialiteUser::fake([
            'id' => 'google-wrong-email',
            'email' => 'wrong@example.com',
            'email_verified' => true,
        ]);

        try {
            $manager->link($user, $wrong);
            $this->fail('A different email was linked.');
        } catch (GoogleAccountException) {
            $this->assertSame(0, DB::table('auth_identities')->count());
        }

        $unverified = $user;
        $unverified->forceFill(['email_verified_at' => null])->save();
        $right = SocialiteUser::fake([
            'id' => 'google-right-email',
            'email' => 'right@example.com',
            'email_verified' => true,
        ]);
        try {
            $manager->link($unverified, $right);
            $this->fail('An unverified account was linked.');
        } catch (GoogleAccountException) {
            $this->assertSame(0, DB::table('auth_identities')->count());
        }
    }
}
