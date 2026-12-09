<?php

namespace Tests\Feature;

use App\Models\CtoEntry;
use App\Models\Document;
use App\Models\OfficeOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentAndCtoTest extends TestCase
{
    use RefreshDatabase;

    public function test_document_upload_rejects_disallowed_mime_and_enforces_ownership(): void
    {
        Storage::fake('local');

        $owner = User::factory()->create(['role' => 'user']);
        $otherUser = User::factory()->create(['role' => 'user']);

        // Reject HTML/XSS upload
        $htmlPayload = 'data:text/html;base64,' . base64_encode('<script>alert(1)</script>');
        $this->actingAs($owner)
            ->postJson('/api/v1/documents', [
                'is_folder' => false,
                'file_name' => 'evil.html',
                'file_data' => $htmlPayload,
            ])
            ->assertStatus(422);

        // Reject HTML/script payload disguised with a spoofed application/pdf data URI
        $spoofedPdfPayload = 'data:application/pdf;base64,' . base64_encode('<html><body><script>alert(1)</script></body></html>');
        $this->actingAs($owner)
            ->postJson('/api/v1/documents', [
                'is_folder' => false,
                'file_name' => 'spoofed.pdf',
                'file_data' => $spoofedPdfPayload,
            ])
            ->assertStatus(422);

        // Invalid non-UUID document route returns 404 rather than DB error
        $this->actingAs($owner)
            ->getJson('/api/v1/documents/not-a-uuid')
            ->assertStatus(404);

        // Allow PDF upload on private local disk
        $pdfPayload = 'data:application/pdf;base64,' . base64_encode('%PDF-1.4 test');
        $uploadRes = $this->actingAs($owner)
            ->postJson('/api/v1/documents', [
                'is_folder' => false,
                'file_name' => 'memo.pdf',
                'file_data' => $pdfPayload,
            ])
            ->assertCreated();

        $docId = $uploadRes->json('data.id');

        // Other regular user cannot rename or delete owner's document
        $this->actingAs($otherUser)
            ->putJson("/api/v1/documents/{$docId}", ['name' => 'hacked.pdf'])
            ->assertStatus(403);

        $this->actingAs($otherUser)
            ->deleteJson("/api/v1/documents/{$docId}")
            ->assertStatus(403);

        $this->actingAs($owner)
            ->get("/api/v1/documents/{$docId}/download")
            ->assertOk();
    }

    public function test_cto_used_entry_requires_sufficient_balance_and_office_order_show_works(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $employee = User::factory()->create(['role' => 'user']);

        $order = OfficeOrder::create([
            'memo_number' => 'OO-2026-01',
            'subject' => 'System Rollout Overtime',
            'date_issued' => '2026-12-01',
            'valid_from' => '2026-12-01',
            'valid_until' => '2026-12-31',
            'is_active' => true,
            'created_by' => $manager->id,
        ]);
        $order->users()->sync([$employee->id]);

        $this->actingAs($employee)
            ->getJson("/api/v1/office-orders/{$order->id}")
            ->assertOk();

        // Attempting to use 8 CTO hours with 0 approved balance fails
        $this->actingAs($employee)
            ->postJson('/api/v1/cto', [
                'type' => 'used',
                'office_order_id' => $order->id,
                'date' => '2026-12-15',
                'hours' => 8,
                'reason' => 'Personal leave',
            ])
            ->assertStatus(422);
    }

    public function test_office_order_calculates_ot_hours_and_time_off_can_split_across_two_orders(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $employee = User::factory()->create(['role' => 'user']);

        // Order A: Saturday 2026-11-07, 08:00-12:00 (4h * 1.5x = 6.0 CTO hrs), expires earlier
        $orderARes = $this->actingAs($manager)
            ->postJson('/api/v1/office-orders', [
                'memo_number' => 'OO-2026-A',
                'subject' => 'Saturday Server Patching',
                'date_issued' => '2026-11-01',
                'valid_from' => '2026-11-01',
                'valid_until' => '2027-01-31',
                'ot_start_date' => '2026-11-07',
                'ot_end_date' => '2026-11-07',
                'ot_start_time' => '08:00',
                'ot_end_time' => '12:00',
                'break_minutes' => 0,
                'is_holiday' => false,
                'is_active' => true,
                'user_ids' => [$employee->id],
            ])
            ->assertCreated();

        $this->assertEquals(6.0, (float) $orderARes->json('data.estimated_cto_hours'));
        $orderAId = $orderARes->json('data.id');

        // Order B: Weekday 2026-11-10, 18:00-22:00 (4h * 1.0x = 4.0 CTO hrs), expires later
        $orderBRes = $this->actingAs($manager)
            ->postJson('/api/v1/office-orders', [
                'memo_number' => 'OO-2026-B',
                'subject' => 'Budget Consolidation OT',
                'date_issued' => '2026-11-10',
                'valid_from' => '2026-11-10',
                'valid_until' => '2027-11-10',
                'ot_start_date' => '2026-11-10',
                'ot_end_date' => '2026-11-10',
                'ot_start_time' => '18:00',
                'ot_end_time' => '22:00',
                'break_minutes' => 0,
                'is_holiday' => false,
                'is_active' => true,
                'user_ids' => [$employee->id],
            ])
            ->assertCreated();

        $this->assertEquals(4.0, (float) $orderBRes->json('data.estimated_cto_hours'));
        $orderBId = $orderBRes->json('data.id');

        // Logging more than Order A's 6.0 cap should fail
        $this->actingAs($employee)
            ->postJson('/api/v1/cto', [
                'type' => 'earned',
                'office_order_id' => $orderAId,
                'date' => '2026-11-07',
                'hours' => 7.0,
                'reason' => 'Server patching',
            ])
            ->assertStatus(422);

        // Log 4.0 hrs on Order A and 4.0 hrs on Order B, then approve both
        $earnA = $this->actingAs($employee)
            ->postJson('/api/v1/cto', [
                'type' => 'earned',
                'office_order_id' => $orderAId,
                'date' => '2026-11-07',
                'hours' => 4.0,
                'reason' => 'Server patching',
            ])
            ->assertCreated();

        $earnB = $this->actingAs($employee)
            ->postJson('/api/v1/cto', [
                'type' => 'earned',
                'office_order_id' => $orderBId,
                'date' => '2026-11-10',
                'hours' => 4.0,
                'reason' => 'Budget OT',
            ])
            ->assertCreated();

        $this->actingAs($manager)->patchJson("/api/v1/cto/{$earnA->json('data.id')}/status", ['status' => 'approved'])->assertOk();
        $this->actingAs($manager)->patchJson("/api/v1/cto/{$earnB->json('data.id')}/status", ['status' => 'approved'])->assertOk();

        // Request 8.0 hrs Time Off using auto_allocate (splits 4.0 from A + 4.0 from B)
        $usedRes = $this->actingAs($employee)
            ->postJson('/api/v1/cto', [
                'type' => 'used',
                'date' => '2026-12-15',
                'hours' => 8.0,
                'reason' => 'Full day CTO',
                'auto_allocate' => true,
            ])
            ->assertCreated();

        $this->assertCount(2, $usedRes->json('data.allocations'));
        $this->actingAs($manager)->patchJson("/api/v1/cto/{$usedRes->json('data.id')}/status", ['status' => 'approved'])->assertOk();

        // Both orders should now have 0 available hours
        $balanceRes = $this->actingAs($employee)->getJson('/api/v1/cto/balance')->assertOk();
        $this->assertEquals(0.0, (float) $balanceRes->json('data.available_balance'));
        $byOrder = collect($balanceRes->json('data.by_order'))->keyBy('office_order_id');
        $this->assertEquals(0.0, (float) $byOrder[$orderAId]['available_hours']);
        $this->assertEquals(0.0, (float) $byOrder[$orderBId]['available_hours']);
    }

    public function test_office_order_alternating_ot_dates_calculates_exact_hours_and_enforces_dates(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $employee = User::factory()->create(['role' => 'user']);

        // Alternating dates: Mon 2026-11-02 (1.0x), Wed 2026-11-04 (Holiday 1.5x), Sat 2026-11-07 (Weekend 1.5x)
        // Daily net = 4.0 hrs -> 4*(1.0 + 1.5 + 1.5) = 16.0 CTO hrs (NOT 6 consecutive days!)
        $res = $this->actingAs($manager)
            ->postJson('/api/v1/office-orders', [
                'memo_number' => 'OO-2026-ALT',
                'subject' => 'Alternating Skeletal Schedule',
                'date_issued' => '2026-11-01',
                'valid_from' => '2026-11-02',
                'valid_until' => '2027-11-07',
                'ot_schedule_mode' => 'custom_dates',
                'ot_dates' => ['2026-11-02', '2026-11-04', '2026-11-07'],
                'ot_holiday_dates' => ['2026-11-04'],
                'ot_start_time' => '17:00',
                'ot_end_time' => '21:00',
                'break_minutes' => 0,
                'is_holiday' => false,
                'is_active' => true,
                'user_ids' => [$employee->id],
            ])
            ->assertCreated();

        $orderId = $res->json('data.id');
        $this->assertEquals('custom_dates', $res->json('data.ot_schedule_mode'));
        $this->assertEquals(['2026-11-02', '2026-11-04', '2026-11-07'], $res->json('data.ot_dates'));
        $this->assertEquals(16.0, (float) $res->json('data.estimated_cto_hours'));

        // Logging OT on an unscheduled gap date (2026-11-03) must fail
        $this->actingAs($employee)
            ->postJson('/api/v1/cto', [
                'type' => 'earned',
                'office_order_id' => $orderId,
                'date' => '2026-11-03',
                'hours' => 4.0,
                'reason' => 'Unauthorized off-day',
            ])
            ->assertStatus(400);

        // Logging OT on an authorized alternating date (2026-11-04) succeeds
        $this->actingAs($employee)
            ->postJson('/api/v1/cto', [
                'type' => 'earned',
                'office_order_id' => $orderId,
                'date' => '2026-11-04',
                'hours' => 6.0,
                'reason' => 'Authorized alternating holiday shift',
            ])
            ->assertCreated();
    }
}
