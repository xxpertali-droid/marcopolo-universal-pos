<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class HotelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The hotel vertical must be active for the rooms/reservations modules.
        \App\Models\Setting::set('business_type', 'hotel');
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-hotel@example.com', 'phone' => '+10000004001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier', 'email' => 'cashier-hotel@example.com', 'phone' => '+10000004002',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    public function test_room_reservation_checkin_checkout_folio(): void
    {
        $admin = $this->admin();

        $roomId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-rooms', [
                'number' => '101', 'type' => 'Deluxe', 'rate_per_night' => 5000,
            ])
            ->assertStatus(201)
            ->json('data.id');

        $reservationId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $roomId, 'guest_name' => 'Sara Ahmed',
                'check_in' => '2026-12-01', 'check_out' => '2026-12-03', 'rate' => 5000,
            ])
            ->assertStatus(201)
            ->json('data.id');

        // Check-in marks the room occupied.
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/hotel-reservations/{$reservationId}/check-in")
            ->assertOk()
            ->assertJsonPath('data.status', 'checked_in');
        $this->assertDatabaseHas('hotel_rooms', ['id' => $roomId, 'status' => 'occupied']);

        // Check-out generates a folio for 2 nights @ 5000 = 10000 and frees the room to cleaning.
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/hotel-reservations/{$reservationId}/check-out")
            ->assertOk()
            ->assertJsonPath('data.folio.nights', 2)
            ->assertJsonPath('data.folio.amount', '10000.00');

        $this->assertDatabaseHas('hotel_folios', ['reservation_id' => $reservationId, 'nights' => 2, 'amount' => 10000]);
        $this->assertDatabaseHas('hotel_rooms', ['id' => $roomId, 'status' => 'cleaning']);
    }

    public function test_cashier_cannot_create_room(): void
    {
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/hotel-rooms', ['number' => '1', 'type' => 'X', 'rate_per_night' => 100])
            ->assertStatus(403);
    }

    public function test_unauthenticated_is_rejected(): void
    {
        $this->getJson('/api/v1/hotel-rooms')->assertStatus(401);
    }
}
