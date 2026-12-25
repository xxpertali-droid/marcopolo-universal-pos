<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductVariantTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@var.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function product(float $price = 100.00, int $stock = 50): Product
    {
        return Product::create([
            'category_id' => Category::create(['name' => 'Cat-'.substr(md5(uniqid('', true)), 0, 16), 'slug' => 'c-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'T-Shirt', 'sku' => 'TSH-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => $price, 'purchase_price' => 40,
            'stock_quantity' => $stock, 'low_stock_threshold' => 1, 'is_active' => true,
        ]);
    }

    public function test_admin_can_manage_product_variants(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product();

        $created = $this->postJson("/api/v1/products/{$product->id}/variants", [
            'name' => 'Red / M', 'sku' => 'TSH-RM', 'barcode' => '111',
            'price' => 120, 'purchase_price' => 50, 'stock_quantity' => 10,
        ])->assertStatus(201)->json('data');

        $this->assertSame('Red / M', $created['name']);
        $this->assertSame(120.0, (float) $created['price']);

        // Update: change price + stock (stock delta mirrors to the product).
        $this->putJson("/api/v1/variants/{$created['id']}", [
            'name' => 'Red / M', 'price' => 130, 'stock_quantity' => 15,
        ])->assertStatus(200);

        $variant = ProductVariant::find($created['id']);
        $this->assertSame(130.0, (float) $variant->price);
        $this->assertSame(15, (int) $variant->stock_quantity);
        $this->assertSame(55, (int) $product->refresh()->stock_quantity); // 50 + (15 - 10)

        // List + eager-loaded on the product payload.
        Sanctum::actingAs($this->user('cashier'));
        $this->assertCount(1, $this->getJson("/api/v1/products/{$product->id}/variants")->json('data'));
        $this->assertCount(1, $this->getJson('/api/v1/products')->json('data')[0]['variants']);
    }

    public function test_order_with_variant_uses_variant_price_and_decrements_stock(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product(price: 100.00, stock: 50);
        $variant = ProductVariant::create([
            'product_id' => $product->id, 'name' => 'Blue / L', 'price' => 130,
            'stock_quantity' => 10, 'is_active' => true,
        ]);

        $r = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        // 2 x 130 = 260 subtotal; +8.75% tax = 282.75.
        $this->assertSame(260.0, (float) $r->json('data.subtotal'));
        $this->assertSame(282.75, (float) $r->json('data.total'));

        $variant->refresh();
        $product->refresh();
        $this->assertSame(8, (int) $variant->stock_quantity);   // 10 - 2
        $this->assertSame(48, (int) $product->stock_quantity);  // 50 - 2

        $item = $r->json('data.items')[0];
        $this->assertSame($variant->id, (int) $item['variant_id']);
        $this->assertSame('Blue / L', $item['variant_name']);
        $this->assertSame(130.0, (float) $item['unit_price']);
    }

    public function test_order_rejects_insufficient_variant_stock(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product();
        $variant = ProductVariant::create([
            'product_id' => $product->id, 'name' => 'S', 'stock_quantity' => 2, 'is_active' => true,
        ]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 5]],
            'payment_method' => 'cash',
        ])->assertStatus(422);
    }

    public function test_order_rejects_variant_belonging_to_another_product(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $a = $this->product();
        $b = $this->product();
        $variant = ProductVariant::create([
            'product_id' => $b->id, 'name' => 'Other', 'stock_quantity' => 10, 'is_active' => true,
        ]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $a->id, 'variant_id' => $variant->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(422);
    }

    public function test_cashier_cannot_add_variant(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product();
        $this->postJson("/api/v1/products/{$product->id}/variants", [
            'name' => 'X', 'stock_quantity' => 1,
        ])->assertStatus(403);
    }
}
