<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class HotelRateRuleTest extends TestCase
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
            'name' => 'Admin', 'email' => 'admin-raterule@example.com', 'phone' => '+10000007001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function room(User $admin, string $number, string $type, float $rate): int
    {
        return $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-rooms', ['number' => $number, 'type' => $type, 'rate_per_night' => $rate])
            ->assertStatus(201)->json('data.id');
    }

    public function test_room_specific_rule_overrides_type_rule_and_base(): void
    {
        $admin = $this->admin();
        $roomId = $this->room($admin, 'PR1', 'Standard', 5000);

        // Type-wide seasonal rule for Standard rooms.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel/rate-rules', [
                'room_type' => 'Standard', 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'rate' => 7000,
            ])->assertStatus(201);

        // Room-specific rule for this room only (higher specificity).
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel/rate-rules', [
                'room_id' => $roomId, 'start_date' => '2026-12-15', 'end_date' => '2026-12-20', 'rate' => 9000,
            ])->assertStatus(201);

        // Resolve on a date inside both windows → the room-specific rule wins.
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/hotel/rate-rules/resolve?room_id={$roomId}&date=2026-12-18")
            ->assertOk()
            ->assertJsonPath('data.base_rate', 5000)
            ->assertJsonPath('data.effective_rate', 9000);

        // Resolve on a date inside only the type window → the type rule applies.
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/hotel/rate-rules/resolve?room_id={$roomId}&date=2026-12-08")
            ->assertOk()
            ->assertJsonPath('data.effective_rate', 7000);

        // Outside every window → the base rate.
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/hotel/rate-rules/resolve?room_id={$roomId}&date=2026-11-10")
            ->assertOk()
            ->assertJsonPath('data.effective_rate', 5000);
    }

    public function test_reservation_uses_resolved_rate_when_none_given(): void
    {
        $admin = $this->admin();
        $roomId = $this->room($admin, 'PR2', 'Deluxe', 8000);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel/rate-rules', [
                'room_type' => 'Deluxe', 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'rate' => 11000,
            ])->assertStatus(201);

        // No explicit rate → the seasonal rule (11000) is applied at booking.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $roomId, 'guest_name' => 'Rule Guest', 'check_in' => '2026-12-10', 'check_out' => '2026-12-12',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.rate', '11000.00');

        // An explicit rate always wins (use a second room — the first is booked
        // for these dates, so the double-booking guard correctly rejects overlap).
        $room2 = $this->room($admin, 'PR2B', 'Deluxe', 8000);
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $room2, 'guest_name' => 'Explicit Guest', 'check_in' => '2026-12-10', 'check_out' => '2026-12-12', 'rate' => 6500,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.rate', '6500.00');
    }

    public function test_rate_rule_is_admin_only(): void
    {
        $cashier = User::create([
            'name' => 'Cashier', 'email' => 'cashier-raterule@example.com', 'phone' => '+10000007002',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/hotel/rate-rules', ['room_type' => 'Standard', 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'rate' => 7000])
            ->assertStatus(403);
    }

    public function test_rate_rule_bulk_and_delete(): void
    {
        $admin = $this->admin();
        $this->room($admin, 'PR3', 'Suite', 12000);

        $ruleId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel/rate-rules', [
                'room_type' => 'Suite', 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'rate' => 15000, 'is_active' => true,
            ])->assertStatus(201)->json('data.id');

        $this->assertDatabaseHas('hotel_rate_rules', ['id' => $ruleId, 'is_active' => 1]);

        // Deactivate via bulk.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel/rate-rules/bulk', ['action' => 'deactivate', 'ids' => [$ruleId]])
            ->assertOk()->assertJsonPath('data.processed', 1);
        $this->assertDatabaseHas('hotel_rate_rules', ['id' => $ruleId, 'is_active' => 0]);

        // Delete.
        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/hotel/rate-rules/{$ruleId}")->assertOk();
        $this->assertDatabaseMissing('hotel_rate_rules', ['id' => $ruleId]);
    }
}
