<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class HotelNightAuditTest extends TestCase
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
            'name' => 'Admin', 'email' => 'admin-nightaudit@example.com', 'phone' => '+10000005001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier', 'email' => 'cashier-nightaudit@example.com', 'phone' => '+10000005002',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function seedStay(User $admin, string $checkIn, string $checkOut, float $rate, array $extra = []): array
    {
        $roomId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-rooms', array_merge([
                'number' => 'A'.rand(100, 999), 'type' => 'Standard', 'rate_per_night' => $rate,
            ], $extra))
            ->assertStatus(201)
            ->json('data.id');

        $reservationId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $roomId, 'guest_name' => 'Guest '.rand(100, 999),
                'check_in' => $checkIn, 'check_out' => $checkOut, 'rate' => $rate,
            ])
            ->assertStatus(201)
            ->json('data.id');

        return [$roomId, $reservationId];
    }

    public function test_night_audit_snapshots_daily_metrics(): void
    {
        $admin = $this->admin();

        // Two occupied rooms checked in on 2026-12-10, one checking out the next day.
        [$room1, $res1] = $this->seedStay($admin, '2026-12-10', '2026-12-11', 5000);
        [$room2, $res2] = $this->seedStay($admin, '2026-12-10', '2026-12-12', 7000);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/hotel-reservations/{$res1}/check-in")->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/hotel-reservations/{$res2}/check-in")->assertOk();

        // Check out room 1 → its folio settles into the 2026-12-11 audit.
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/hotel-reservations/{$res1}/check-out")->assertOk();

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel/night-audit/run', ['business_date' => '2026-12-11'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.business_date', '2026-12-11')
            ->json('data');

        // One occupied room (room 2, still checked in) and one departure.
        $this->assertEquals(1, $response['occupied_rooms']);
        $this->assertEquals(1, $response['departures']);
        $this->assertEquals(1, $response['checked_in']);
        // Room revenue for the folio closed on the 11th: 1 night @ 5000.
        $this->assertEquals(5000.0, (float) $response['room_revenue']);
        $this->assertEquals(5000.0, (float) $response['total_revenue']);
        // ADR = room revenue / occupied rooms.
        $this->assertEquals(5000.0, (float) $response['adr']);
        $this->assertEquals(2, $response['total_rooms']);
        $this->assertEquals(50.0, (float) $response['occupancy_rate']);

        $this->assertDatabaseHas('hotel_night_audits', ['business_date' => '2026-12-11', 'status' => 'open']);
    }

    public function test_night_audit_is_idempotent_per_date(): void
    {
        $admin = $this->admin();
        [$room, $res] = $this->seedStay($admin, '2026-12-15', '2026-12-16', 4000);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$res}/check-in")->assertOk();
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$res}/check-out")->assertOk();

        $first = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel/night-audit/run', ['business_date' => '2026-12-16'])
            ->assertStatus(201)->json('data.id');
        $second = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel/night-audit/run', ['business_date' => '2026-12-16'])
            ->assertStatus(201)->json('data.id');

        // Same row updated, not a duplicate.
        $this->assertEquals($first, $second);
        $this->assertSame(1, \App\Models\HotelNightAudit::where('business_date', '2026-12-16')->count());
    }

    public function test_close_requires_no_active_guests_unless_forced(): void
    {
        $admin = $this->admin();
        [$room, $res] = $this->seedStay($admin, '2026-12-20', '2026-12-22', 6000);
        // Guest still checked in — never checked out.
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$res}/check-in")->assertOk();

        $auditId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel/night-audit/run', ['business_date' => '2026-12-21'])
            ->assertStatus(201)->json('data.id');

        // Closing is refused while a guest is checked in.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/hotel/night-audit/{$auditId}/close")
            ->assertStatus(422);

        // Forcing the close succeeds.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/hotel/night-audit/{$auditId}/close", ['force' => true])
            ->assertOk()
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.closed_by.id', $admin->id);

        // Reopen returns it to open.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/hotel/night-audit/{$auditId}/reopen")
            ->assertOk()
            ->assertJsonPath('data.status', 'open');
    }

    public function test_night_audit_is_admin_only(): void
    {
        $cashier = $this->cashier();
        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/hotel/night-audit/run', ['business_date' => '2026-12-25'])
            ->assertStatus(403);
    }

    public function test_index_and_show_list_audits(): void
    {
        $admin = $this->admin();
        [$room, $res] = $this->seedStay($admin, '2026-12-28', '2026-12-29', 3500);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$res}/check-in")->assertOk();
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$res}/check-out")->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel/night-audit/run', ['business_date' => '2026-12-29'])
            ->assertStatus(201);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel/night-audit?all=true')
            ->assertOk()
            ->assertJsonPath('data.items.0.business_date', '2026-12-29');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel/night-audit/show?business_date=2026-12-29')
            ->assertOk()
            ->assertJsonPath('data.business_date', '2026-12-29');
    }
}
