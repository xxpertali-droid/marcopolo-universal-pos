<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RestaurantTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-rest@example.com', 'phone' => '+10000001001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier', 'email' => 'cashier-rest@example.com', 'phone' => '+10000001002',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function makeOrder(User $cashier): PosOrder
    {
        $product = Product::create([
            'category_id' => Category::create(['name' => 'Food', 'slug' => 'food-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'Biryani', 'sku' => 'BRY-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 100, 'purchase_price' => 50, 'stock_quantity' => 50,
            'low_stock_threshold' => 1, 'is_active' => true,
        ]);

        $order = PosOrder::create([
            'order_number' => 'POS-1001',
            'user_id' => $cashier->id,
            'subtotal' => 100, 'tax' => 8.75, 'discount_amount' => 0, 'total' => 108.75,
            'paid_amount' => 108.75, 'credit_amount' => 0, 'payment_method' => 'cash',
            'currency' => 'PKR', 'status' => 'paid',
        ]);

        PosOrderItem::create([
            'pos_order_id' => $order->id, 'product_id' => $product->id,
            'product_name' => 'Biryani', 'unit_price' => 100, 'quantity' => 1, 'line_total' => 100,
        ]);

        return $order;
    }

    public function test_admin_can_create_table(): void
    {
        $response = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/restaurant-tables', [
                'name' => 'Table 5', 'code' => 'T5', 'capacity' => 4,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.status', 'available')
            ->assertJsonPath('data.name', 'Table 5');

        $this->assertDatabaseHas('restaurant_tables', ['code' => 'T5']);
    }

    public function test_table_code_is_derived_from_name_when_not_supplied(): void
    {
        // The UI form only sends name/capacity/status — the backend must derive
        // a unique code (the floor-grid identifier) so the table can be saved.
        $res = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/restaurant-tables', [
                'name' => 'Window 2', 'capacity' => 4, 'status' => 'available',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.code', 'Window 2');

        $this->assertDatabaseHas('restaurant_tables', ['name' => 'Window 2', 'code' => 'Window 2']);
    }

    public function test_duplicate_table_names_get_unique_codes(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/restaurant-tables', ['name' => 'Corner', 'status' => 'available'])
            ->assertStatus(201)
            ->assertJsonPath('data.code', 'Corner');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/restaurant-tables', ['name' => 'Corner', 'status' => 'available'])
            ->assertStatus(201)
            ->assertJsonPath('data.code', 'Corner-1');

        // Both codes are stored, distinct, and present in the list.
        $this->assertDatabaseHas('restaurant_tables', ['name' => 'Corner', 'code' => 'Corner']);
        $this->assertDatabaseHas('restaurant_tables', ['name' => 'Corner', 'code' => 'Corner-1']);
    }

    public function test_update_keeps_existing_code_when_none_supplied(): void
    {
        $admin = $this->admin();
        $id = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/restaurant-tables', ['name' => 'Patio', 'code' => 'PT-1', 'capacity' => 6])
            ->json('data.id');

        // The form edits name/capacity/status only (no code) — the code is kept.
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/restaurant-tables/'.$id, ['name' => 'Patio 2', 'capacity' => 8, 'status' => 'available'])
            ->assertStatus(200)
            ->assertJsonPath('data.code', 'PT-1')
            ->assertJsonPath('data.name', 'Patio 2');
    }

    public function test_cashier_can_list_tables(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/restaurant-tables', ['name' => 'T1', 'code' => 'T1']);

        $this->actingAs($this->cashier(), 'sanctum')
            ->getJson('/api/v1/restaurant-tables')
            ->assertOk()
            ->assertJsonStructure(['data' => ['items', 'meta' => ['total']]]);
    }

    public function test_kitchen_complete_marks_served_and_drops_from_queue(): void
    {
        $cashier = $this->cashier();
        $order = $this->makeOrder($cashier);

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/v1/kitchen/tickets')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1);

        $this->actingAs($cashier, 'sanctum')
            ->patchJson("/api/v1/kitchen/tickets/{$order->id}/complete")
            ->assertOk()
            ->assertJsonPath('data.kitchen_status', 'served');

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/v1/kitchen/tickets')
            ->assertOk()
            ->assertJsonPath('data.meta.total', 0);
    }

    public function test_kitchen_complete_closes_open_kot_tickets(): void
    {
        $cashier = $this->cashier();
        $order = $this->makeOrder($cashier);

        $ticketId = $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/v1/kitchen/orders/{$order->id}/kot")
            ->assertStatus(201)
            ->json('data.id');

        // The KDS payload exposes the order's KOTs so the screen can advance them.
        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/v1/kitchen/tickets')
            ->assertOk()
            ->assertJsonPath('data.items.0.kitchen_tickets.0.id', $ticketId)
            ->assertJsonPath('data.items.0.kitchen_tickets.0.status', 'pending');

        $this->actingAs($cashier, 'sanctum')
            ->patchJson("/api/v1/kitchen/kots/{$ticketId}/status", ['status' => 'preparing'])
            ->assertOk()
            ->assertJsonPath('data.status', 'preparing');

        $this->actingAs($cashier, 'sanctum')
            ->patchJson("/api/v1/kitchen/tickets/{$order->id}/complete")
            ->assertOk()
            ->assertJsonPath('data.kitchen_status', 'served');

        $this->assertDatabaseHas('kitchen_tickets', ['id' => $ticketId, 'status' => 'served']);
        $this->assertDatabaseHas('kitchen_ticket_items', ['kitchen_ticket_id' => $ticketId, 'status' => 'served']);
        $this->assertDatabaseHas('pos_order_items', ['pos_order_id' => $order->id, 'kot_status' => 'served']);
    }

    public function test_unauthenticated_is_rejected(): void
    {
        $this->getJson('/api/v1/restaurant-tables')->assertStatus(401);
    }

    public function test_cashier_cannot_create_table(): void
    {
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/restaurant-tables', ['name' => 'X', 'code' => 'X'])
            ->assertStatus(403);
    }
}
