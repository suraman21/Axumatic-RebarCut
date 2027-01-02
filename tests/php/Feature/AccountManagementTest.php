<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Hash;

final class AccountManagementTest extends TestCase
{
    public function test_verified_session_can_update_profile_and_password_with_csrf(): void
    {
        $user = $this->makeUser([
            'email' => 'account@example.com',
            'first_name' => 'Before',
            'last_name' => 'Name',
            'role' => 'member',
        ]);
        $this->actingAs($user, 'web');
        $this->withSession(['_token' => 'account-csrf']);
        $this->app['env'] = 'production';

        $this->patchJson('/auth/profile', [
            'first_name' => 'After',
            'last_name' => 'Person',
            'email' => 'attacker@example.com',
            'role' => 'admin',
        ], ['X-CSRF-TOKEN' => 'account-csrf'])
            ->assertOk()
            ->assertJsonPath('data.user.first_name', 'After');

        $user->refresh();
        $this->assertSame('account@example.com', $user->getAttribute('email'));
        $this->assertSame('member', $user->getAttribute('role'));

        $this->putJson('/auth/password', [
            'current_password' => 'wrong-password',
            'password' => 'a-new-secure-password',
            'password_confirmation' => 'a-new-secure-password',
        ], ['X-CSRF-TOKEN' => 'account-csrf'])->assertUnprocessable();
        $this->assertTrue(Hash::check('correct-horse-12', $user->fresh()->getAuthPassword()));

        $this->putJson('/auth/password', [
            'current_password' => 'correct-horse-12',
            'password' => 'a-new-secure-password',
            'password_confirmation' => 'a-new-secure-password',
        ], ['X-CSRF-TOKEN' => 'account-csrf'])->assertOk();
        $this->assertTrue(Hash::check('a-new-secure-password', $user->fresh()->getAuthPassword()));
    }

    public function test_account_write_without_csrf_is_rejected(): void
    {
        $user = $this->makeUser(['first_name' => 'Unchanged']);
        $this->actingAs($user, 'web');
        $this->app['env'] = 'production';

        $this->patchJson('/auth/profile', ['first_name' => 'Changed'])->assertStatus(419);
        $this->assertSame('Unchanged', $user->fresh()->getAttribute('first_name'));
    }

    public function test_login_issues_a_secure_http_only_session_and_csrf_cookie(): void
    {
        $user = $this->makeUser(['email' => 'cookie@example.com']);
        $this->withSession(['_token' => 'login-csrf']);
        $this->app['env'] = 'production';
        $this->app['config']->set('session.secure', true);
        $this->app['config']->set('session.http_only', true);
        $this->app['config']->set('session.same_site', 'lax');

        $response = $this->postJson('/auth/login', [
            'email' => 'cookie@example.com',
            'password' => 'correct-horse-12',
        ], ['X-CSRF-TOKEN' => 'login-csrf'])->assertOk();

        $sessionCookie = collect($response->headers->getCookies())
            ->first(static fn ($cookie): bool => $cookie->getName() === config('session.cookie'));
        $this->assertNotNull($sessionCookie);
        $this->assertTrue($sessionCookie->isSecure());
        $this->assertTrue($sessionCookie->isHttpOnly());
        $this->assertSame('lax', $sessionCookie->getSameSite());
        $this->assertNotNull(collect($response->headers->getCookies())
            ->first(static fn ($cookie): bool => $cookie->getName() === 'XSRF-TOKEN'));
        $this->assertAuthenticatedAs($user, 'web');

        $this->getJson('/auth/csrf')->assertOk()->assertJsonStructure(['data' => ['token']]);
    }

    public function test_retired_account_page_redirects_and_me_hides_secrets(): void
    {
        $unverified = $this->makeUser(['email' => 'unverified@example.com', 'email_verified_at' => null]);
        $this->actingAs($unverified, 'web');
        $this->get('/auth/account')->assertRedirect('/app');

        $this->app['auth']->forgetGuards();
        $verified = $this->makeUser(['email' => 'verified-account@example.com']);
        $this->actingAs($verified, 'web');
        $response = $this->getJson('/auth/me')->assertOk();
        $this->assertSame($verified->getAuthIdentifier(), $response->json('data.user.id'));
        $this->assertArrayNotHasKey('password_hash', $response->json('data.user'));
        $this->assertArrayNotHasKey('password', $response->json('data.user'));

        $this->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.provider', 'fortify')
            ->assertJsonPath('data.user.id', $verified->getAuthIdentifier());
    }
}
