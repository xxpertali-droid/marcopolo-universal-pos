<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class HotelReportingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\Setting::set('business_type', 'hotel');
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-reporting@example.com', 'phone' => '+10000006001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function seedStay(User $admin, string $number, string $checkIn, string $checkOut, float $rate): array
    {
        $roomId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-rooms', ['number' => $number, 'type' => 'Standard', 'rate_per_night' => $rate])
            ->assertStatus(201)->json('data.id');

        $reservationId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $roomId, 'guest_name' => 'Guest '.$number,
                'check_in' => $checkIn, 'check_out' => $checkOut, 'rate' => $rate,
            ])
            ->assertStatus(201)->json('data.id');

        return [$roomId, $reservationId];
    }

    public function test_adr_revpar_report(): void
    {
        $admin = $this->admin();
        [$room, $res] = $this->seedStay($admin, 'R1', '2026-12-01', '2026-12-03', 4000);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$res}/check-in")->assertOk();
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$res}/check-out")->assertOk();

        // Folio closed on the 3rd: 2 nights @ 4000 = 8000 room revenue.
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel/reports/adr-revpar?from=2026-12-01&to=2026-12-03')
            ->assertOk()
            ->assertJsonPath('data.room_revenue', 8000)
            ->assertJsonPath('data.occupied_nights', 2)
            ->assertJsonPath('data.adr', 4000)
            // RevPAR = room revenue / available room-nights (1 room × 3 nights = 3).
            ->assertJsonPath('data.revpar', 2666.67)
            ->assertJsonPath('data.total_rooms', 1);
    }

    public function test_booking_performance_counts_statuses(): void
    {
        $admin = $this->admin();
        [$room1, $res1] = $this->seedStay($admin, 'B1', '2026-12-05', '2026-12-06', 3000);
        [$room2, $res2] = $this->seedStay($admin, 'B2', '2026-12-06', '2026-12-07', 3000);

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$res1}/check-in")->assertOk();
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$res2}/cancel", [
            'reason' => 'Guest cancelled for personal reasons', 'fee' => 500,
        ])->assertOk()->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancel_reason', 'Guest cancelled for personal reasons')
            ->assertJsonPath('data.cancellation_fee', '500.00');

        $this->assertDatabaseHas('hotel_reservations', ['id' => $res2, 'status' => 'cancelled', 'cancel_reason' => 'Guest cancelled for personal reasons']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel/reports/booking-performance?from=2026-12-05&to=2026-12-06')
            ->assertOk()
            ->assertJsonPath('data.total_bookings', 2)
            ->assertJsonPath('data.cancellation_rate', 50);
    }

    public function test_cancel_frees_room_and_rejects_double_cancel(): void
    {
        $admin = $this->admin();
        [$room, $res] = $this->seedStay($admin, 'C1', '2026-12-10', '2026-12-11', 2500);

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$res}/cancel", ['reason' => 'No-show risk'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');

        // The room is freed back to available (no other live reservation).
        $this->assertDatabaseHas('hotel_rooms', ['id' => $room, 'status' => 'available']);

        // Cancelling an already-cancelled reservation is refused.
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$res}/cancel", ['reason' => 'Again'])
            ->assertStatus(422);
    }

    public function test_outstanding_folios_and_cancellation_report(): void
    {
        $admin = $this->admin();
        [$room, $res] = $this->seedStay($admin, 'O1', '2026-12-15', '2026-12-16', 5000);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$res}/check-in")->assertOk();
        // Check out but do not settle → an open (outstanding) folio is generated.
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$res}/check-out")->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel/reports/outstanding-folios')
            ->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.total_outstanding', 5000);

        [$room2, $res2] = $this->seedStay($admin, 'O2', '2026-12-20', '2026-12-21', 3500);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$res2}/cancel", ['reason' => 'Cancelled'])->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel/reports/cancellations?from=2026-12-20&to=2026-12-20')
            ->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.rows.0.cancel_reason', 'Cancelled');
    }

    public function test_housekeeping_performance_report(): void
    {
        $admin = $this->admin();
        [$room, $res] = $this->seedStay($admin, 'H1', '2026-12-22', '2026-12-23', 4000);
        $housekeeper = User::create([
            'name' => 'Housekeeper', 'email' => 'hk-reporting@example.com', 'phone' => '+10000006002',
            'password' => Hash::make('password'), 'role' => 'staff', 'status' => 'active',
        ]);

        $taskId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-housekeeping', [
                'room_id' => $room, 'task_type' => 'cleaning', 'assigned_to' => $housekeeper->id, 'priority' => 'high',
            ])
            ->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/hotel-housekeeping/{$taskId}/status", ['status' => 'done'])->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel/reports/housekeeping-performance')
            ->assertOk()
            ->assertJsonPath('data.done', 1)
            ->assertJsonPath('data.completion_rate', 100);
    }
}
