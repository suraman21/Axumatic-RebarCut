<?php

declare(strict_types=1);

namespace Tests\Feature;

final class SecurityHardeningTest extends TestCase
{
    public function test_cross_origin_preflight_is_not_granted(): void
    {
        $response = $this->call('OPTIONS', '/api/uploads', [], [], [], [
            'HTTP_ORIGIN' => 'https://attacker.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type',
        ]);

        $response->assertStatus(204);
        $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
        $this->assertFalse($response->headers->has('Access-Control-Allow-Headers'));
    }

    public function test_cross_origin_actual_response_does_not_grant_access(): void
    {
        $response = $this->getJson('/api/uploads', ['Origin' => 'https://attacker.example']);
        $response->assertUnauthorized();
        $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
    }

    public function test_role_cannot_be_escalated_through_profile_input(): void
    {
        $user = $this->makeUser(['role' => 'member']);
        $this->actingAs($user, 'web');
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class);

        $this->patchJson('/auth/profile', [
            'first_name' => 'Member',
            'role' => 'admin',
        ])->assertOk();

        $this->assertSame('member', $user->fresh()->getAttribute('role'));
    }
}
