<?php

namespace Tests\Feature;

use App\Models\RestaurantReservation;
use App\Models\RestaurantTable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RestaurantReservationTest extends TestCase
{
    use RefreshDatabase;

    private ?User $adminUser = null;
    private ?User $cashierUser = null;

    private function admin(): User
    {
        return $this->adminUser ??= User::create([
            'name' => 'Admin', 'email' => 'admin-resv@example.com', 'phone' => '+10000001101',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return $this->cashierUser ??= User::create([
            'name' => 'Cashier', 'email' => 'cashier-resv@example.com', 'phone' => '+10000001102',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function table(): RestaurantTable
    {
        return RestaurantTable::create(['name' => 'Window 3', 'code' => 'W3', 'capacity' => 4, 'status' => 'available']);
    }

    public function test_admin_can_create_reservation(): void
    {
        $table = $this->table();

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/restaurant-reservations', [
                'restaurant_table_id' => $table->id,
                'guest_name' => 'Ali Khan',
                'guest_phone' => '+923001234567',
                'guests_count' => 4,
                'reserved_at' => now()->addHours(2)->toDateTimeString(),
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.guest_name', 'Ali Khan')
            ->assertJsonPath('data.status', 'reserved')
            ->assertJsonPath('data.table.code', 'W3');

        $this->assertDatabaseHas('restaurant_reservations', ['guest_name' => 'Ali Khan', 'status' => 'reserved']);
    }

    public function test_reservation_marks_table_reserved_when_available(): void
    {
        $table = $this->table();

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/restaurant-reservations', [
                'restaurant_table_id' => $table->id,
                'guest_name' => 'Party of 6',
                'guests_count' => 6,
                'reserved_at' => now()->addHour()->toDateTimeString(),
            ]);

        $this->assertDatabaseHas('restaurant_tables', ['id' => $table->id, 'status' => 'reserved']);
    }

    public function test_seat_marks_reservation_seated_and_table_occupied(): void
    {
        $table = $this->table();
        $res = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/restaurant-reservations', [
                'restaurant_table_id' => $table->id,
                'guest_name' => 'Dinner',
                'reserved_at' => now()->toDateTimeString(),
            ])
            ->json('data');

        $this->actingAs($this->admin(), 'sanctum')
            ->patchJson("/api/v1/restaurant-reservations/{$res['id']}/seat")
            ->assertOk()
            ->assertJsonPath('data.status', 'seated');

        $this->assertDatabaseHas('restaurant_tables', ['id' => $table->id, 'status' => 'occupied']);
    }

    public function test_cancel_releases_reserved_table(): void
    {
        $table = $this->table();
        $res = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/restaurant-reservations', [
                'restaurant_table_id' => $table->id,
                'guest_name' => 'No Show',
                'reserved_at' => now()->addHour()->toDateTimeString(),
            ])
            ->json('data');

        $this->actingAs($this->admin(), 'sanctum')
            ->patchJson("/api/v1/restaurant-reservations/{$res['id']}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('restaurant_tables', ['id' => $table->id, 'status' => 'available']);
    }

    public function test_cashier_can_list_reservations(): void
    {
        $table = $this->table();
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/restaurant-reservations', [
                'restaurant_table_id' => $table->id,
                'guest_name' => 'Walk-in Booking',
                'reserved_at' => now()->addHours(3)->toDateTimeString(),
            ]);

        $this->actingAs($this->cashier(), 'sanctum')
            ->getJson('/api/v1/restaurant-reservations')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonStructure(['data' => ['items', 'meta' => ['total']]]);
    }

    public function test_reservations_can_be_filtered_by_date(): void
    {
        $table = $this->table();
        $admin = $this->admin();
        $today = now()->toDateString();
        $tomorrow = now()->addDay()->toDateString();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/restaurant-reservations', [
                'restaurant_table_id' => $table->id, 'guest_name' => 'Today Guest',
                'reserved_at' => $today.' 19:00:00',
            ]);
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/restaurant-reservations', [
                'restaurant_table_id' => $table->id, 'guest_name' => 'Tomorrow Guest',
                'reserved_at' => $tomorrow.' 19:00:00',
            ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/restaurant-reservations?date='.$today)
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.guest_name', 'Today Guest');
    }

    public function test_cashier_cannot_create_reservation(): void
    {
        $table = $this->table();

        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/restaurant-reservations', [
                'restaurant_table_id' => $table->id,
                'guest_name' => 'X',
                'reserved_at' => now()->addHour()->toDateTimeString(),
            ])
            ->assertStatus(403);
    }

    public function test_unauthenticated_is_rejected(): void
    {
        $this->getJson('/api/v1/restaurant-reservations')->assertStatus(401);
    }

    public function test_validation_requires_table_and_guest(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/restaurant-reservations', ['guest_name' => 'No Table'])
            ->assertStatus(422);
    }
}
