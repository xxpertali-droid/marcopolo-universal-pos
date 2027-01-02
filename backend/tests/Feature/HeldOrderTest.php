<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HeldOrderTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'@held.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function product(float $price = 10.00, int $stock = 50): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        return Product::create([
            'category_id' => $cat->id, 'name' => 'Item', 'sku' => 'ITM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => $price, 'purchase_price' => 3, 'stock_quantity' => $stock, 'low_stock_threshold' => 1, 'is_active' => true,
        ]);
    }

    private function payload(Product $p, int $qty = 2, array $extra = []): array
    {
        return array_merge([
            'items' => [['product_id' => $p->id, 'quantity' => $qty]],
            'discount' => 0,
            'notes' => 'Table 4',
        ], $extra);
    }

    public function test_cashier_can_hold_order_with_server_computed_totals(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product(price: 20.00);
        $customer = Customer::create(['name' => 'Ali', 'phone' => '+1000111000']);

        $r = $this->postJson('/api/v1/held-orders', $this->payload($product, 3, [
            'customer_id' => $customer->id, 'customer_name' => 'Ali', 'discount' => 10,
        ]));

        $r->assertStatus(201)
            ->assertJsonPath('data.status', 'held')
            ->assertJsonPath('data.cashier', 'Cashier')
            ->assertJsonPath('data.customer', 'Ali')
            ->assertJsonPath('data.items_count', 3)
            ->assertJsonPath('data.subtotal', '60.00');

        // 60 - 10 = 50 taxable; tax 8.75% = 4.375 → 4.38; total 54.38
        $r->assertJsonPath('data.discount_amount', '10.00')
            ->assertJsonPath('data.tax', '4.38')
            ->assertJsonPath('data.total', '54.38');

        $this->assertDatabaseCount('held_orders', 1);
        $this->assertDatabaseHas('held_orders', ['customer_id' => $customer->id, 'status' => 'held']);
        $this->assertDatabaseHas('held_orders', ['subtotal' => '60.00', 'discount_amount' => '10.00', 'total' => '54.38']);
    }

    public function test_index_lists_held_orders_with_cashier(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product();
        $this->postJson('/api/v1/held-orders', $this->payload($product, 2));

        $r = $this->getJson('/api/v1/held-orders');
        $r->assertStatus(200)->assertJsonPath('data.meta.total', 1);
        $this->assertSame('Admin', $r->json('data.items.0.cashier'));
        $this->assertSame(2, $r->json('data.items.0.items_count'));
    }

    public function test_cashier_can_edit_held_order(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product(price: 5.00);
        $id = $this->postJson('/api/v1/held-orders', $this->payload($product, 2))->json('data.id');

        $r = $this->putJson("/api/v1/held-orders/{$id}", [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
            'notes' => 'Updated — extra 3',
        ]);
        $r->assertStatus(200)
            ->assertJsonPath('data.items_count', 5)
            ->assertJsonPath('data.subtotal', '25.00')
            ->assertJsonPath('data.notes', 'Updated — extra 3');
    }

    public function test_cashier_can_delete_held_order(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product();
        $id = $this->postJson('/api/v1/held-orders', $this->payload($product))->json('data.id');

        $this->deleteJson("/api/v1/held-orders/{$id}")->assertStatus(200);
        $this->assertDatabaseMissing('held_orders', ['id' => $id]);
    }

    public function test_held_order_rejects_invalid_quantity(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product();
        $this->postJson('/api/v1/held-orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 0]],
        ])->assertStatus(422);
    }

    public function test_held_order_requires_at_least_one_item(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/held-orders', ['items' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items']);
    }

    public function test_unauthenticated_cannot_access_held_orders(): void
    {
        $this->getJson('/api/v1/held-orders')->assertStatus(401);
    }
}
