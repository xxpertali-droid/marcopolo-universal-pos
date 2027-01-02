<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class HotelPackageTest extends TestCase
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
            'name' => 'Admin', 'email' => 'admin-package@example.com', 'phone' => '+10000009001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function room(User $admin, string $number, float $rate): int
    {
        return $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-rooms', ['number' => $number, 'type' => 'Standard', 'rate_per_night' => $rate])
            ->assertStatus(201)->json('data.id');
    }

    private function package(User $admin, array $overrides = []): int
    {
        return $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-packages', array_merge([
                'name' => 'Weekend Escape', 'includes' => 'Breakfast + airport pickup',
                'rate_type' => 'per_night', 'price' => 12000, 'is_active' => true,
            ], $overrides))
            ->assertStatus(201)->json('data.id');
    }

    public function test_package_crud(): void
    {
        $admin = $this->admin();
        $id = $this->package($admin, ['rate_type' => 'per_stay', 'price' => 25000]);

        $this->assertDatabaseHas('hotel_packages', ['id' => $id, 'name' => 'Weekend Escape', 'rate_type' => 'per_stay']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/hotel-packages')
            ->assertOk()
            ->assertJsonPath('data.items.0.name', 'Weekend Escape');

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/hotel-packages/{$id}", ['name' => 'Midweek Deal', 'rate_type' => 'per_stay', 'price' => 30000])
            ->assertOk()
            ->assertJsonPath('data.name', 'Midweek Deal')
            ->assertJsonPath('data.price', '30000.00');

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/hotel-packages/{$id}")->assertOk();
        $this->assertDatabaseMissing('hotel_packages', ['id' => $id]);
    }

    public function test_package_prices_reservation_when_no_explicit_rate(): void
    {
        $admin = $this->admin();
        $roomId = $this->room($admin, 'PK1', 8000);
        $packageId = $this->package($admin, ['rate_type' => 'per_stay', 'price' => 30000]);

        // 3-night stay @ per_stay 30000 → 10000/night amortized.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $roomId, 'guest_name' => 'Pkg Guest',
                'check_in' => '2026-12-10', 'check_out' => '2026-12-13',
                'package_id' => $packageId,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.rate', '10000.00')
            ->assertJsonPath('data.package.id', $packageId)
            ->assertJsonPath('data.package.name', 'Weekend Escape');
    }

    public function test_explicit_rate_wins_over_package(): void
    {
        $admin = $this->admin();
        $roomId = $this->room($admin, 'PK2', 8000);
        $packageId = $this->package($admin, ['rate_type' => 'per_night', 'price' => 12000]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $roomId, 'guest_name' => 'Explicit Pkg',
                'check_in' => '2026-12-20', 'check_out' => '2026-12-21',
                'package_id' => $packageId, 'rate' => 6500,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.rate', '6500.00');
    }

    public function test_destroy_blocked_while_reservation_uses_package(): void
    {
        $admin = $this->admin();
        $roomId = $this->room($admin, 'PK3', 8000);
        $packageId = $this->package($admin);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/hotel-reservations', [
                'room_id' => $roomId, 'guest_name' => 'Locked Pkg',
                'check_in' => '2026-12-25', 'check_out' => '2026-12-26',
                'package_id' => $packageId,
            ])->assertStatus(201);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/hotel-packages/{$packageId}")->assertStatus(422);
        $this->assertDatabaseHas('hotel_packages', ['id' => $packageId]);
    }

    public function test_package_write_is_admin_only(): void
    {
        $cashier = User::create([
            'name' => 'Cashier', 'email' => 'cashier-package@example.com', 'phone' => '+10000009002',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/hotel-packages', ['name' => 'No Access Pkg', 'rate_type' => 'per_night', 'price' => 1000])
            ->assertStatus(403);
    }
}
