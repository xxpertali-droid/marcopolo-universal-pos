<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BrandsAndUnitsTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@bu.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function category(): Category
    {
        return Category::create(['name' => 'Cat-'.substr(md5(uniqid('', true)), 0, 16), 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
    }

    public function test_admin_can_create_and_list_brands_and_units(): void
    {
        Sanctum::actingAs($this->user('admin'));

        $this->postJson('/api/v1/brands', ['name' => 'Coca-Cola'])->assertStatus(201);
        $this->postJson('/api/v1/units', ['name' => 'Bottle', 'symbol' => 'btl'])->assertStatus(201);
        $this->postJson('/api/v1/units', ['name' => 'Kilogram', 'symbol' => 'kg'])->assertStatus(201);

        $this->assertSame('Coca-Cola', Brand::where('name', 'Coca-Cola')->first()->name);
        $this->assertSame('kg', Unit::where('name', 'Kilogram')->first()->symbol);

        Sanctum::actingAs($this->user('cashier'));
        $brands = $this->getJson('/api/v1/brands')->assertStatus(200)->json('data');
        $units = $this->getJson('/api/v1/units')->assertStatus(200)->json('data');
        $this->assertCount(1, $brands);
        $this->assertCount(2, $units);
    }

    public function test_product_can_be_created_with_brand_and_unit(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $brand = Brand::create(['name' => 'Nestle']);
        $unit = Unit::create(['name' => 'Box', 'symbol' => 'box']);

        $r = $this->postJson('/api/v1/products', [
            'category_id' => $this->category()->id,
            'brand_id' => $brand->id,
            'unit_id' => $unit->id,
            'name' => 'Milk',
            'purchase_price' => 100,
            'selling_price' => 130,
            'stock_quantity' => 10,
        ])->assertStatus(201);

        $this->assertSame('Nestle', $r->json('data.brand.name'));
        $this->assertSame('Box', $r->json('data.unit.name'));
        $this->assertSame($brand->id, (int) $r->json('data.brand_id'));
    }

    public function test_brand_and_unit_cannot_be_deleted_while_in_use(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $brand = Brand::create(['name' => 'In Use']);
        $unit = Unit::create(['name' => 'Piece', 'symbol' => 'pcs']);
        Product::create([
            'category_id' => $this->category()->id, 'brand_id' => $brand->id, 'unit_id' => $unit->id,
            'name' => 'Widget', 'sku' => 'SKU-W-'.substr(md5(uniqid('', true)), 0, 16), 'selling_price' => 10, 'purchase_price' => 5,
            'stock_quantity' => 1, 'low_stock_threshold' => 1, 'is_active' => true,
        ]);

        $this->deleteJson("/api/v1/brands/{$brand->id}")->assertStatus(409);
        $this->deleteJson("/api/v1/units/{$unit->id}")->assertStatus(409);
        $this->assertNotNull(Brand::find($brand->id));
        $this->assertNotNull(Unit::find($unit->id));
    }

    public function test_cashier_cannot_create_brand_or_unit(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/brands', ['name' => 'X'])->assertStatus(403);
        $this->postJson('/api/v1/units', ['name' => 'Y'])->assertStatus(403);
    }

    public function test_guest_cannot_create_brand_or_unit(): void
    {
        $this->postJson('/api/v1/brands', ['name' => 'X'])->assertStatus(401);
        $this->postJson('/api/v1/units', ['name' => 'Y'])->assertStatus(401);
    }

    public function test_invalid_brand_id_on_product_is_rejected(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->postJson('/api/v1/products', [
            'category_id' => $this->category()->id,
            'brand_id' => 99999,
            'name' => 'Bad',
            'purchase_price' => 1,
            'selling_price' => 2,
            'stock_quantity' => 0,
        ])->assertStatus(422);
    }
}
