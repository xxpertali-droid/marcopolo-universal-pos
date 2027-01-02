<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class HotelMaintenanceTest extends TestCase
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
            'name' => 'Admin', 'email' => 'admin-maint@example.com', 'phone' => '+10000008001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function room(User $admin, string $number, float $rate = 4000): int
    {
        return $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-rooms', ['number' => $number, 'type' => 'Standard', 'rate_per_night' => $rate])
            ->assertStatus(201)->json('data.id');
    }

    public function test_open_request_puts_room_out_of_order_and_resolve_frees_it(): void
    {
        $admin = $this->admin();
        $roomId = $this->room($admin, 'M1');

        $requestId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-maintenance', [
                'room_id' => $roomId, 'title' => 'AC not cooling', 'category' => 'ac', 'priority' => 'high',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'open')
            ->json('data.id');

        // The room goes to maintenance (out of order).
        $this->assertDatabaseHas('hotel_rooms', ['id' => $roomId, 'status' => 'maintenance']);

        // In progress, then resolved → room freed back to available.
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/hotel-maintenance/{$requestId}/status", ['status' => 'in_progress'])->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/hotel-maintenance/{$requestId}/status", ['status' => 'resolved'])->assertOk();

        $this->assertDatabaseHas('hotel_maintenance_requests', ['id' => $requestId, 'status' => 'resolved']);
        $this->assertDatabaseHas('hotel_rooms', ['id' => $roomId, 'status' => 'available']);
    }

    public function test_open_request_does_not_yank_occupied_room(): void
    {
        $admin = $this->admin();
        $roomId = $this->room($admin, 'M2');

        // Check a guest into the room.
        $resId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $roomId, 'guest_name' => 'Occupied Guest', 'check_in' => '2026-12-01', 'check_out' => '2026-12-03', 'rate' => 4000,
            ])->assertStatus(201)->json('data.id');
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$resId}/check-in")->assertOk();
        $this->assertDatabaseHas('hotel_rooms', ['id' => $roomId, 'status' => 'occupied']);

        // A maintenance request does NOT override an occupied room.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-maintenance', [
                'room_id' => $roomId, 'title' => 'Leak reported', 'category' => 'plumbing',
            ])->assertStatus(201);
        $this->assertDatabaseHas('hotel_rooms', ['id' => $roomId, 'status' => 'occupied']);
    }

    public function test_resolving_one_request_keeps_room_down_if_another_open(): void
    {
        $admin = $this->admin();
        $roomId = $this->room($admin, 'M3');

        $r1 = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-maintenance', ['room_id' => $roomId, 'title' => 'Lock broken', 'category' => 'lock'])->json('data.id');
        $r2 = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-maintenance', ['room_id' => $roomId, 'title' => 'Power issue', 'category' => 'electrical'])->json('data.id');

        // Resolve one → room stays down (the other is still open).
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-maintenance/{$r1}/status", ['status' => 'resolved'])->assertOk();
        $this->assertDatabaseHas('hotel_rooms', ['id' => $roomId, 'status' => 'maintenance']);

        // Resolve the other → room freed.
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-maintenance/{$r2}/status", ['status' => 'resolved'])->assertOk();
        $this->assertDatabaseHas('hotel_rooms', ['id' => $roomId, 'status' => 'available']);
    }

    public function test_list_and_delete(): void
    {
        $admin = $this->admin();
        $roomId = $this->room($admin, 'M4');

        $requestId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-maintenance', ['room_id' => $roomId, 'title' => 'TV not working', 'category' => 'appliance'])->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel-maintenance?status=open')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/hotel-maintenance/{$requestId}")->assertOk();
        $this->assertDatabaseMissing('hotel_maintenance_requests', ['id' => $requestId]);
        // Deleting the last open request frees the room.
        $this->assertDatabaseHas('hotel_rooms', ['id' => $roomId, 'status' => 'available']);
    }
}
