<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Stock counts (stocktaking) — POST /stock-counts, PATCH items, complete/cancel.
 */
class StockCountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-sc@test.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function product(int $stock, ?string $businessType = null, string $sku = null): Product
    {
        return Product::create([
            'category_id' => Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'Item', 'sku' => $sku ?? 'ITM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 100, 'purchase_price' => 50, 'stock_quantity' => $stock,
            'low_stock_threshold' => 1, 'is_active' => true, 'business_type' => $businessType,
        ]);
    }

    public function test_start_count_snapshots_active_business_products(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);

        $p1 = $this->product(12);
        $p2 = $this->product(7);
        $this->product(99, 'medical'); // other business — must NOT be counted

        $r = $this->postJson('/api/v1/stock-counts')->assertStatus(201);
        $items = collect($r->json('data.items'));

        $this->assertCount(2, $items, 'only active-business products are counted');
        $this->assertEquals(12, $items->firstWhere('product_id', $p1->id)['system_quantity']);
        $this->assertEquals(7, $items->firstWhere('product_id', $p2->id)['system_quantity']);
        $this->assertDatabaseHas('stock_counts', ['status' => 'open']);
    }

    public function test_record_count_and_complete_applies_adjustment(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);

        $product = $this->product(10);
        $countId = $this->postJson('/api/v1/stock-counts')->json('data.id');
        $itemId = $this->getJson("/api/v1/stock-counts/{$countId}")->json('data.items.0.id');

        // Count 10 → 13: variance +3.
        $this->patchJson("/api/v1/stock-counts/{$countId}/items/{$itemId}", ['counted_quantity' => 13])
            ->assertOk()->assertJsonPath('data.variance', 3);

        $this->postJson("/api/v1/stock-counts/{$countId}/complete")->assertStatus(200)
            ->assertJsonPath('data.status', 'completed');

        // Stock corrected to the counted value; a stocktake adjustment recorded.
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 13]);
        $this->assertDatabaseHas('stock_adjustments', ['product_id' => $product->id, 'type' => 'stocktake', 'quantity_change' => 3]);
        $this->assertDatabaseHas('stock_counts', ['id' => $countId, 'status' => 'completed']);
    }

    public function test_branch_count_updates_store_inventory(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);

        $branch = Branch::create(['name' => 'Main', 'address' => 'Addr', 'phone' => '+1000000000']);
        $product = $this->product(0);
        Inventory::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 20]);

        $countId = $this->postJson('/api/v1/stock-counts', ['branch_id' => $branch->id])->json('data.id');
        $itemId = $this->getJson("/api/v1/stock-counts/{$countId}")->json('data.items.0.id');

        $this->patchJson("/api/v1/stock-counts/{$countId}/items/{$itemId}", ['counted_quantity' => 18])->assertOk();
        $this->postJson("/api/v1/stock-counts/{$countId}/complete")->assertStatus(200);

        $this->assertDatabaseHas('inventory', ['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 18]);
    }

    public function test_cancel_does_not_change_stock(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);

        $product = $this->product(10);
        $countId = $this->postJson('/api/v1/stock-counts')->json('data.id');
        $itemId = $this->getJson("/api/v1/stock-counts/{$countId}")->json('data.items.0.id');

        $this->patchJson("/api/v1/stock-counts/{$countId}/items/{$itemId}", ['counted_quantity' => 99])->assertOk();
        $this->postJson("/api/v1/stock-counts/{$countId}/cancel")->assertStatus(200)
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 10]);
    }

    public function test_closed_count_cannot_be_edited_or_completed_again(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);

        $this->product(5);
        $countId = $this->postJson('/api/v1/stock-counts')->json('data.id');
        $itemId = $this->getJson("/api/v1/stock-counts/{$countId}")->json('data.items.0.id');

        $this->postJson("/api/v1/stock-counts/{$countId}/complete")->assertStatus(200);

        $this->patchJson("/api/v1/stock-counts/{$countId}/items/{$itemId}", ['counted_quantity' => 1])->assertStatus(422);
        $this->postJson("/api/v1/stock-counts/{$countId}/complete")->assertStatus(422);
    }

    public function test_stock_counts_are_admin_only(): void
    {
        $this->getJson('/api/v1/stock-counts')->assertStatus(401);
        Sanctum::actingAs($this->user('cashier'));
        $this->getJson('/api/v1/stock-counts')->assertStatus(403);
        $this->postJson('/api/v1/stock-counts')->assertStatus(403);
    }
}
