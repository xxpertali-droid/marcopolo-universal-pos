<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Refund integrity for variant- and batch-tracked stock.
 *
 * A sale decrements the variant's own stock and each FEFO batch's quantity in
 * addition to the product aggregate. A refund must restore ALL THREE, otherwise
 * refunded variant/batch-tracked goods stay deducted forever (stock drift).
 */
class RefundStockRestoreTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'admin'): User
    {
        return User::create([
            'name' => ucfirst($role),
            'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@refund.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function product(float $stock = 20): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);

        return Product::create([
            'category_id' => $cat->id,
            'name' => 'Refund Item',
            'sku' => 'RFN-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 100,
            'purchase_price' => 50,
            'stock_quantity' => $stock,
            'low_stock_threshold' => 1,
            'is_active' => true,
        ]);
    }

    public function test_refund_restores_variant_stock(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product(20);
        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Large',
            'sku' => 'RFN-V-'.substr(md5(uniqid('', true)), 0, 8),
            'selling_price' => 100,
            'stock_quantity' => 5,
        ]);

        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data.id');

        $this->assertSame(3, (int) $variant->fresh()->stock_quantity, 'sale must decrement the variant');

        $this->postJson("/api/v1/orders/{$orderId}/refund", [])->assertStatus(200);

        $this->assertSame(5, (int) $variant->fresh()->stock_quantity, 'refund must restore the variant');
        $this->assertSame(20.0, (float) $product->fresh()->stock_quantity, 'refund must restore the aggregate');
    }

    public function test_refund_restores_batch_quantity(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product(30);
        $batch = ProductBatch::create([
            'product_id' => $product->id,
            'batch_number' => 'B-'.substr(md5(uniqid('', true)), 0, 8),
            'quantity' => 10,
            'expiry_date' => now()->addYear()->toDateString(),
        ]);

        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 4]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data.id');

        $this->assertSame(6, (int) $batch->fresh()->quantity, 'sale must decrement the batch');

        $this->postJson("/api/v1/orders/{$orderId}/refund", [])->assertStatus(200);

        $this->assertSame(10, (int) $batch->fresh()->quantity, 'refund must restore the batch quantity');
        $this->assertSame(30.0, (float) $product->fresh()->stock_quantity, 'refund must restore the aggregate');
    }
}
