<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class HotelBookingChannelTest extends TestCase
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
            'name' => 'Admin', 'email' => 'admin-channel@example.com', 'phone' => '+10000008001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function stay(User $admin, string $number, string $checkIn, string $checkOut, float $rate, string $channel): int
    {
        $roomId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-rooms', ['number' => $number, 'type' => 'Standard', 'rate_per_night' => $rate])
            ->assertStatus(201)->json('data.id');

        return $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $roomId, 'guest_name' => 'Channel '.$number,
                'check_in' => $checkIn, 'check_out' => $checkOut, 'rate' => $rate,
                'booking_channel' => $channel,
            ])->assertStatus(201)->json('data.id');
    }

    public function test_reservation_sets_and_exposes_booking_channel(): void
    {
        $admin = $this->admin();
        $resId = $this->stay($admin, 'CH1', '2026-12-10', '2026-12-12', 5000, 'booking_com');

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/hotel-reservations/{$resId}")
            ->assertOk()
            ->assertJsonPath('data.booking_channel', 'booking_com');

        $this->assertDatabaseHas('hotel_reservations', ['id' => $resId, 'booking_channel' => 'booking_com']);
    }

    public function test_invalid_channel_is_rejected(): void
    {
        $admin = $this->admin();
        $roomId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-rooms', ['number' => 'CH2', 'type' => 'Standard', 'rate_per_night' => 5000])
            ->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $roomId, 'guest_name' => 'Bad Channel',
                'check_in' => '2026-12-10', 'check_out' => '2026-12-12',
                'booking_channel' => 'airbnb_legacy',
            ])->assertStatus(422);
    }

    public function test_index_filters_by_channel(): void
    {
        $admin = $this->admin();
        $this->stay($admin, 'CH3', '2026-12-10', '2026-12-11', 5000, 'direct');
        $this->stay($admin, 'CH4', '2026-12-11', '2026-12-12', 5000, 'expedia');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel-reservations?booking_channel=expedia&per_page=100')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.booking_channel', 'expedia');
    }

    public function test_channel_mix_report_aggregates(): void
    {
        $admin = $this->admin();
        $bookingCom = $this->stay($admin, 'CH5', '2026-12-01', '2026-12-03', 4000, 'booking_com');
        $this->stay($admin, 'CH6', '2026-12-02', '2026-12-03', 3000, 'direct');

        // Check out the booking_com stay → creates its folio (2 nights @ 4000 = 8000).
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$bookingCom}/check-in")->assertOk();
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/hotel-reservations/{$bookingCom}/check-out")->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel/reports/channel-mix?from=2026-12-01&to=2026-12-03')
            ->assertOk()
            ->assertJsonPath('data.total_bookings', 2)
            ->assertJsonPath('data.total_revenue', 8000);
    }
}
