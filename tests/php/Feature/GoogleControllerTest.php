<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class GoogleControllerTest extends TestCase
{
    public function test_retired_google_callback_does_not_authenticate_or_change_identity(): void
    {
        $user = $this->makeUser();
        $this->linkIdentity($user, 'google', 'google-callback-subject');

        $this->get('/auth/google/callback?code=fake&state=fake')
            ->assertRedirect('/app');

        $this->assertGuest('web');
        $this->assertSame(1, User::query()->count());
        $this->assertSame(1, DB::table('auth_identities')->count());
    }

    public function test_retired_google_entry_points_do_not_create_an_account(): void
    {
        $this->get('/auth/google/redirect')->assertRedirect('/app');
        $this->get('/auth/google/link')->assertRedirect('/app');

        $this->assertGuest('web');
        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, DB::table('auth_identities')->count());
    }
}
