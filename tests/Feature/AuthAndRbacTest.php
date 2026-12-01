<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Tests\TestCase;

class AuthAndRbacTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register_update_profile_and_change_password(): void
    {
        $registerResponse = $this->postJson('/api/v1/register', [
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'email' => 'juan@surigao.gov.ph',
            'password' => 'SecurePass123!',
            'password_confirmation' => 'SecurePass123!',
        ]);

        $registerResponse->assertCreated()
            ->assertJsonPath('data.user.role', 'user');

        $token = $registerResponse->json('data.access_token');

        $this->withToken($token)
            ->patchJson('/api/v1/me', [
                'first_name' => 'Juanito',
                'last_name' => 'Dela Cruz',
            ])
            ->assertOk()
            ->assertJsonPath('data.first_name', 'Juanito');

        $this->withToken($token)
            ->patchJson('/api/v1/me/password', [
                'current_password' => 'SecurePass123!',
                'password' => 'NewSecurePass123!',
                'password_confirmation' => 'NewSecurePass123!',
            ])
            ->assertOk();
    }

    public function test_manager_can_access_cto_overview_and_reports_but_regular_user_cannot(): void
    {
        $regularUser = User::factory()->create(['role' => 'user']);
        $manager = User::factory()->create(['role' => 'manager']);

        $this->actingAs($regularUser)
            ->getJson('/api/v1/cto/overview')
            ->assertStatus(403);

        $this->actingAs($regularUser)
            ->getJson('/api/v1/reports/tasks/export')
            ->assertStatus(403);

        $this->actingAs($manager)
            ->getJson('/api/v1/cto/overview')
            ->assertOk();
    }

    public function test_broadcast_channel_authorizes_only_matching_uuid_string(): void
    {
        $userA = User::factory()->create(['id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa']);
        $userB = User::factory()->create(['id' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb']);

        $channels = Broadcast::getChannels();
        $callback = $channels['App.Models.User.{id}'];

        $this->assertTrue($callback($userA, $userA->id));
        $this->assertFalse($callback($userA, $userB->id));
    }
}
