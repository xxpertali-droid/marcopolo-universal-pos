<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Stock-transfer integrity.
 *
 * A warehouse→branch transfer moves units from the undivided warehouse pool
 * into a branch allocation. `warehouseAt()` is derived as
 * `stock_quantity - sum(branch_stock)`, so the transfer must reduce the
 * warehouse pool by EXACTLY the transferred quantity — reducing `stock_quantity`
 * while also raising `branch_stock` reduces the pool twice.
 */
class StockTransferIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'admin'): User
    {
        return User::create([
            'name' => ucfirst($role),
            'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@transfer.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function branch(string $name): Branch
    {
        return Branch::create([
            'name' => $name,
            'code' => 'B'.substr(md5(uniqid('', true)), 0, 8),
            'is_active' => true,
        ]);
    }

    private function product(float $stock = 100): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);

        return Product::create([
            'category_id' => $cat->id,
            'name' => 'Transfer Item',
            'sku' => 'TRF-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 10,
            'purchase_price' => 5,
            'stock_quantity' => $stock,
            'low_stock_threshold' => 1,
            'is_active' => true,
        ]);
    }

    public function test_warehouse_to_branch_transfer_moves_the_quantity_exactly_once(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $branch = $this->branch('Downtown');
        $product = $this->product(100);

        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id,
            'to_branch_id' => $branch->id,
            'quantity' => 10,
        ])->assertStatus(201);

        $product->refresh();
        $this->assertSame(10.0, (float) BranchStock::where('product_id', $product->id)->where('branch_id', $branch->id)->value('quantity'));
        // The warehouse pool must drop by exactly 10 (100 -> 90), not 20.
        $this->assertSame(90.0, $product->warehouseAt());
        // Total stock is conserved: the units moved, they were not created or destroyed.
        $this->assertSame(100.0, (float) $product->stock_quantity);
    }

    public function test_branch_to_branch_transfer_conserves_total_stock(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $a = $this->branch('A');
        $b = $this->branch('B');
        $product = $this->product(100);

        // Put 40 into branch A first.
        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id, 'to_branch_id' => $a->id, 'quantity' => 40,
        ])->assertStatus(201);

        $product->refresh();
        $this->assertSame(60.0, $product->warehouseAt());

        // Move 15 from A to B.
        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id, 'from_branch_id' => $a->id, 'to_branch_id' => $b->id, 'quantity' => 15,
        ])->assertStatus(201);

        $product->refresh();
        $this->assertSame(25.0, (float) BranchStock::where('product_id', $product->id)->where('branch_id', $a->id)->value('quantity'));
        $this->assertSame(15.0, (float) BranchStock::where('product_id', $product->id)->where('branch_id', $b->id)->value('quantity'));
        // Branch→branch must not change the warehouse pool or the global total.
        $this->assertSame(60.0, $product->warehouseAt());
        $this->assertSame(100.0, (float) $product->stock_quantity);
    }

    public function test_warehouse_transfer_rejects_more_than_the_warehouse_pool(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $a = $this->branch('A');
        $b = $this->branch('B');
        $product = $this->product(50);

        // Allocate 40 to A, leaving 10 in the warehouse.
        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id, 'to_branch_id' => $a->id, 'quantity' => 40,
        ])->assertStatus(201);

        // 20 is more than the 10 left in the warehouse pool → rejected.
        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id, 'to_branch_id' => $b->id, 'quantity' => 20,
        ])->assertStatus(422);

        $product->refresh();
        $this->assertSame(10.0, $product->warehouseAt());
    }
}
