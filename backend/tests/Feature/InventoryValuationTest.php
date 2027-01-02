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

class InventoryValuationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@iv.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function product(float $cost, string $businessType = null): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16), 'business_type' => $businessType]);
        return Product::create([
            'category_id' => $cat->id, 'name' => 'Item', 'sku' => 'ITM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 10, 'purchase_price' => $cost, 'stock_quantity' => 0,
            'low_stock_threshold' => 1, 'is_active' => true, 'business_type' => $businessType,
        ]);
    }

    public function test_valuation_computes_cost_value(): void
    {
        $branch = Branch::create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true]);
        $p1 = $this->product(5.00);
        $p2 = $this->product(2.50);
        Inventory::create(['branch_id' => $branch->id, 'product_id' => $p1->id, 'quantity' => 10]);
        Inventory::create(['branch_id' => $branch->id, 'product_id' => $p2->id, 'quantity' => 4]);

        Sanctum::actingAs($this->user('admin'));
        $r = $this->getJson('/api/v1/inventory/valuation?branch_id='.$branch->id);
        $r->assertOk()
            ->assertJsonPath('data.total_value', '60.00')
            ->assertJsonCount(2, 'data.items');
    }

    public function test_valuation_is_per_store(): void
    {
        $b1 = Branch::create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true]);
        $b2 = Branch::create(['name' => 'Second', 'code' => 'SEC', 'is_active' => true]);
        $product = $this->product(10.00);
        Inventory::create(['branch_id' => $b1->id, 'product_id' => $product->id, 'quantity' => 3]);
        Inventory::create(['branch_id' => $b2->id, 'product_id' => $product->id, 'quantity' => 7]);

        Sanctum::actingAs($this->user('admin'));
        $this->getJson('/api/v1/inventory/valuation')
            ->assertOk()
            ->assertJsonPath('data.total_value', '100.00')
            ->assertJsonCount(2, 'data.by_branch');
    }
}
