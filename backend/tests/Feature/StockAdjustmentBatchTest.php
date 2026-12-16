<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockAdjustmentBatchTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@sa.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function product(int $stock = 50): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.Str::uuid()]);
        return Product::create([
            'category_id' => $cat->id, 'name' => 'Item', 'sku' => 'ITM-'.Str::uuid(),
            'selling_price' => 10, 'purchase_price' => 3, 'stock_quantity' => $stock,
            'low_stock_threshold' => 5, 'is_active' => true,
        ]);
    }

    public function test_admin_can_record_batch_adjustment(): void
    {
        $branch = Branch::create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true]);
        $a = $this->product(10);
        $b = $this->product(20);

        Sanctum::actingAs($this->user('admin'));
        $r = $this->postJson('/api/v1/stock-adjustments/batch', [
            'branch_id' => $branch->id,
            'type' => 'stocktake',
            'reference' => 'ST-2026',
            'items' => [
                ['product_id' => $a->id, 'quantity_change' => 5, 'reason' => 'Found 5 extra'],
                ['product_id' => $b->id, 'quantity_change' => -3, 'reason' => 'Damaged'],
            ],
        ]);

        $r->assertStatus(201)
            ->assertJsonPath('data.reference', 'ST-2026')
            ->assertJsonCount(2, 'data.items');

        $this->assertDatabaseCount('stock_adjustment_items', 2);
        $this->assertSame(15, (int) $a->fresh()->stock_quantity);
        $this->assertSame(17, (int) $b->fresh()->stock_quantity);
    }

    public function test_batch_rolls_back_when_any_line_would_go_negative(): void
    {
        $branch = Branch::create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true]);
        $a = $this->product(10);
        $b = $this->product(2);

        Sanctum::actingAs($this->user('admin'));
        $this->postJson('/api/v1/stock-adjustments/batch', [
            'branch_id' => $branch->id,
            'type' => 'stocktake',
            'items' => [
                ['product_id' => $a->id, 'quantity_change' => 5],
                ['product_id' => $b->id, 'quantity_change' => -10],
            ],
        ])->assertStatus(422);

        // Nothing was applied.
        $this->assertDatabaseCount('stock_adjustment_items', 0);
        $this->assertSame(10, (int) $a->fresh()->stock_quantity);
        $this->assertSame(2, (int) $b->fresh()->stock_quantity);
    }

    public function test_cashier_cannot_record_batch_adjustment(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/stock-adjustments/batch', [
            'type' => 'stocktake',
            'items' => [['product_id' => 1, 'quantity_change' => 1]],
        ])->assertStatus(403);
    }
}
