<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Restaurant POS-facing endpoints: reservation no-show (releases the table) and
 * the ready-notifications poll the POS uses to show "Table X: order ready".
 */
class RestaurantPosIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Rest Admin', 'email' => 'rest-admin-'.substr(md5(uniqid('', true)), 0, 16).'@local.test', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Rest Cashier', 'email' => 'rest-cashier-'.substr(md5(uniqid('', true)), 0, 16).'@local.test', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'restaurant');
        Setting::set('table_service_enabled', true);
        Setting::set('kitchen_display_enabled', true);
        Setting::set('service_charge_enabled', true);
        Setting::set('service_charge_rate', 10);
        Setting::set('auto_send_kot', false);
    }

    private function table(): int
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        return $this->postJson('/api/v1/restaurant-tables', [
            'name' => 'T'.rand(1, 50), 'capacity' => 4, 'floor' => 'Ground', 'section' => 'Main',
        ])->assertStatus(201)->json('data')['id'];
    }

    private function menuItem(): Product
    {
        $cat = Category::create(['name' => 'Main-'.substr(md5(uniqid('', true)), 0, 16), 'slug' => 'main-'.substr(md5(uniqid('', true)), 0, 16), 'business_type' => 'restaurant']);
        return Product::create([
            'category_id' => $cat->id, 'business_type' => 'restaurant',
            'name' => 'Dish-'.substr(md5(uniqid('', true)), 0, 16), 'sku' => 'DSH-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 500, 'purchase_price' => 300, 'stock_quantity' => 50,
        ]);
    }

    public function test_reservation_no_show_releases_table(): void
    {
        $tableId = $this->table();
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $reservation = $this->postJson('/api/v1/restaurant-reservations', [
            'restaurant_table_id' => $tableId,
            'guest_name' => 'NoShow Guest',
            'guest_phone' => '+1000008888',
            'guests_count' => 2,
            'reserved_at' => now()->toDateString(),
        ])->assertStatus(201)->json('data');

        // The table was reserved by the booking.
        $this->assertSame('reserved', $this->getJson('/api/v1/restaurant-tables/'.$tableId)->json('data')['status']);

        // No-show releases it back to available.
        $this->patchJson("/api/v1/restaurant-reservations/{$reservation['id']}/no-show")->assertOk();
        $this->assertSame('available', $this->getJson('/api/v1/restaurant-tables/'.$tableId)->json('data')['status']);
    }

    public function test_ready_notifications_poll_returns_ready_ticket(): void
    {
        $tableId = $this->table();
        $product = $this->menuItem();
        Sanctum::actingAs($this->cashier());

        // Create a dine-in order seated at the table.
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'restaurant_table_id' => $tableId,
            'order_type' => 'dine_in',
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');

        $this->patchJson("/api/v1/restaurant/tables/{$tableId}/seat", ['order_id' => $order['id']])->assertOk();

        // Generate a KOT, then mark it ready.
        $kot = $this->postJson("/api/v1/kitchen/orders/{$order['id']}/kot")->assertStatus(201)->json('data');
        $this->patchJson("/api/v1/kitchen/kots/{$kot['id']}/status", ['status' => 'ready'])->assertOk();

        // The POS poll finds the ready ticket with table context.
        $notifications = $this->getJson('/api/v1/restaurant/ready-notifications?since='.urlencode(now()->subMinutes(10)->toIso8601String()))
            ->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(1, $notifications['count']);
        $this->assertArrayHasKey('table_id', $notifications['items'][0]);
    }
}
