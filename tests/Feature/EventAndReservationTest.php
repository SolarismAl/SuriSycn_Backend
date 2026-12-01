<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EventAndReservationTest extends TestCase
{
    use RefreshDatabase;

    public function test_back_to_back_reservations_are_allowed_while_overlapping_ones_conflict(): void
    {
        $user = User::factory()->create(['role' => 'staff']);

        Reservation::create([
            'room_name' => 'Conference Room A',
            'requested_by' => $user->id,
            'start_time' => '2026-12-10 09:00:00',
            'end_time' => '2026-12-10 10:00:00',
            'status' => 'approved',
        ]);

        // Back-to-back 10:00 - 11:00 should succeed
        $this->actingAs($user)
            ->postJson('/api/v1/reservations', [
                'room_name' => 'Conference Room A',
                'start_time' => '2026-12-10 10:00:00',
                'end_time' => '2026-12-10 11:00:00',
            ])
            ->assertCreated();

        // Overlapping 09:30 - 10:30 should fail with 409
        $this->actingAs($user)
            ->postJson('/api/v1/reservations', [
                'room_name' => 'Conference Room A',
                'start_time' => '2026-12-10 09:30:00',
                'end_time' => '2026-12-10 10:30:00',
            ])
            ->assertStatus(409);
    }

    public function test_meeting_conflict_detection_works_and_ics_escapes_newlines(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $attendee = User::factory()->create(['role' => 'user']);

        $first = $this->actingAs($admin)
            ->postJson('/api/v1/events', [
                'title' => "Weekly Sync\nMALICIOUS:INJECTION",
                'description' => "Agenda line 1\nAgenda line 2",
                'start_date' => '2026-12-11 09:00:00',
                'end_date' => '2026-12-11 10:00:00',
                'is_meeting' => true,
                'tagged_users' => [$attendee->id],
            ])
            ->assertCreated();

        $eventId = $first->json('data.id');

        // Overlapping meeting for same tagged user must return 409
        $this->actingAs($admin)
            ->postJson('/api/v1/events', [
                'title' => 'Conflicting Meeting',
                'start_date' => '2026-12-11 09:30:00',
                'end_date' => '2026-12-11 10:30:00',
                'is_meeting' => true,
                'tagged_users' => [$attendee->id],
            ])
            ->assertStatus(409);

        // ICS export must escape newlines instead of emitting raw injected lines
        $icsResponse = $this->actingAs($admin)->get("/api/v1/events/{$eventId}/export");
        $icsResponse->assertOk();
        $this->assertStringNotContainsString("\nMALICIOUS:INJECTION", $icsResponse->getContent());
    }
}
