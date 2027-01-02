<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InventoryTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@inv.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function branch(): Branch
    {
        return Branch::create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true]);
    }

    private function product(int $stock = 50): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        return Product::create([
            'category_id' => $cat->id, 'name' => 'Item', 'sku' => 'ITM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 10, 'purchase_price' => 3, 'stock_quantity' => $stock,
            'low_stock_threshold' => 5, 'is_active' => true,
        ]);
    }

    public function test_cashier_can_read_inventory(): void
    {
        $branch = $this->branch();
        $product = $this->product(50);
        Inventory::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 50, 'reorder_level' => 5]);

        Sanctum::actingAs($this->user('cashier'));
        $this->getJson('/api/v1/inventory?branch_id='.$branch->id)
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.available_quantity', 50);
    }

    public function test_admin_can_update_reserved_and_reorder(): void
    {
        $branch = $this->branch();
        $product = $this->product(50);
        $inv = Inventory::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 50, 'reorder_level' => 5]);

        Sanctum::actingAs($this->user('admin'));
        $this->putJson("/api/v1/inventory/{$inv->id}", ['reserved_quantity' => 10, 'reorder_level' => 15])
            ->assertOk()
            ->assertJsonPath('data.reserved_quantity', 10)
            ->assertJsonPath('data.reorder_level', 15)
            ->assertJsonPath('data.available_quantity', 40);
    }

    public function test_reserved_cannot_exceed_quantity(): void
    {
        $branch = $this->branch();
        $product = $this->product(50);
        $inv = Inventory::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 50]);

        Sanctum::actingAs($this->user('admin'));
        $this->putJson("/api/v1/inventory/{$inv->id}", ['reserved_quantity' => 60])->assertStatus(422);
    }

    public function test_adjust_cannot_go_negative(): void
    {
        $branch = $this->branch();
        $product = $this->product(50);
        $inv = Inventory::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 2]);

        Sanctum::actingAs($this->user('admin'));
        $this->postJson("/api/v1/inventory/{$inv->id}/adjust", ['delta' => -5])->assertStatus(422);
        $this->postJson("/api/v1/inventory/{$inv->id}/adjust", ['delta' => -1])
            ->assertOk()
            ->assertJsonPath('data.quantity', 1);
    }

    public function test_low_stock_endpoint(): void
    {
        $branch = $this->branch();
        $low = $this->product(2);
        $ok = $this->product(50);
        Inventory::create(['branch_id' => $branch->id, 'product_id' => $low->id, 'quantity' => 2, 'reorder_level' => 5]);
        Inventory::create(['branch_id' => $branch->id, 'product_id' => $ok->id, 'quantity' => 50, 'reorder_level' => 5]);

        Sanctum::actingAs($this->user('cashier'));
        $this->getJson('/api/v1/inventory/low-stock?branch_id='.$branch->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_id', $low->id);
    }

    public function test_out_of_stock_endpoint_returns_only_zero_quantity_rows(): void
    {
        $branch = $this->branch();
        $out = $this->product(0);
        $inStock = $this->product(20);
        Inventory::create(['branch_id' => $branch->id, 'product_id' => $out->id, 'quantity' => 0, 'reorder_level' => 5]);
        Inventory::create(['branch_id' => $branch->id, 'product_id' => $inStock->id, 'quantity' => 20, 'reorder_level' => 5]);

        Sanctum::actingAs($this->user('cashier'));
        $this->getJson('/api/v1/inventory/out-of-stock?branch_id='.$branch->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_id', $out->id);
    }
}
