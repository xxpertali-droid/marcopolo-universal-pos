<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CashRegisterTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@reg.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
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

    public function test_cashier_can_open_register(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $r = $this->postJson('/api/v1/cash-registers/open', ['opening_balance' => 100]);
        $r->assertStatus(201)->assertJsonPath('data.status', 'open')->assertJsonPath('data.opening_balance', '100.00');
    }

    public function test_cannot_open_two_registers(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/cash-registers/open', ['opening_balance' => 100])->assertStatus(201);
        $this->postJson('/api/v1/cash-registers/open', ['opening_balance' => 50])->assertStatus(422);
    }

    public function test_sale_links_to_open_register_and_close_computes_variance(): void
    {
        $cashier = $this->user('cashier');
        Sanctum::actingAs($cashier);
        $product = $this->product(price: 10.00);
        $rid = $this->postJson('/api/v1/cash-registers/open', ['opening_balance' => 100])->json('data.id');

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $this->assertDatabaseHas('pos_orders', ['cash_register_id' => $rid]);

        // 2 × 10 = 20 subtotal; tax 8.75% = 1.75; total 21.75. expected = 100 + 21.75 = 121.75
        $r = $this->postJson("/api/v1/cash-registers/{$rid}/close", ['actual_balance' => 120.00]);
        $r->assertStatus(200)
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.cash_sales', '21.75')
            ->assertJsonPath('data.expected_balance', '121.75')
            ->assertJsonPath('data.actual_balance', '120.00')
            ->assertJsonPath('data.difference', '-1.75');
    }

    public function test_cashier_can_record_cash_in_and_out(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $rid = $this->postJson('/api/v1/cash-registers/open', ['opening_balance' => 50])->json('data.id');

        $this->postJson("/api/v1/cash-registers/{$rid}/cash-in", ['amount' => 20, 'reason' => 'Float added'])->assertStatus(201);
        $this->postJson("/api/v1/cash-registers/{$rid}/cash-out", ['amount' => 5, 'reason' => 'Change'])->assertStatus(201);

        $r = $this->getJson("/api/v1/cash-registers/{$rid}");
        $r->assertJsonPath('data.cash_in', '20.00')->assertJsonPath('data.cash_out', '5.00');
        $this->assertDatabaseCount('cash_register_entries', 2);
    }

    public function test_cashier_cannot_operate_another_register(): void
    {
        $owner = $this->user('cashier');
        Sanctum::actingAs($owner);
        $rid = $this->postJson('/api/v1/cash-registers/open', ['opening_balance' => 100])->json('data.id');

        Sanctum::actingAs($this->user('cashier'));
        $this->postJson("/api/v1/cash-registers/{$rid}/close", ['actual_balance' => 100])->assertStatus(403);
    }

    public function test_unauthenticated_cannot_access_registers(): void
    {
        $this->getJson('/api/v1/cash-registers')->assertStatus(401);
    }
}
