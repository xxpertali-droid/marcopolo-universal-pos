<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductSerial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BatchSerialTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@bs.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function product(int $stock = 100): Product
    {
        return Product::create([
            'category_id' => Category::create(['name' => 'Cat-'.substr(md5(uniqid('', true)), 0, 16), 'slug' => 'c-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'Medicine', 'sku' => 'MED-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 50, 'purchase_price' => 30,
            'stock_quantity' => $stock, 'low_stock_threshold' => 1, 'is_active' => true,
        ]);
    }

    public function test_admin_can_manage_batches_and_stock_mirrors(): void
    {
        // Batches are gated by the `batches` module — run under a vertical that
        // enables it (medical).
        \App\Models\Setting::set('business_type', 'medical');
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product();

        $b = $this->postJson("/api/v1/products/{$product->id}/batches", [
            'batch_number' => 'B-001', 'expiry_date' => '2027-06-30', 'quantity' => 20, 'cost_price' => 25,
        ])->assertStatus(201)->json('data');

        $this->assertSame('B-001', $b['batch_number']);
        $this->assertSame(120, (int) $product->refresh()->stock_quantity); // 100 + 20

        // Update quantity 20 -> 15 mirrors -5.
        $this->putJson("/api/v1/batches/{$b['id']}", [
            'batch_number' => 'B-001', 'expiry_date' => '2027-06-30', 'quantity' => 15, 'cost_price' => 25,
        ])->assertStatus(200);
        $this->assertSame(115, (int) $product->refresh()->stock_quantity);

        Sanctum::actingAs($this->user('cashier'));
        $this->assertCount(1, $this->getJson("/api/v1/products/{$product->id}/batches")->json('data'));
    }

    public function test_sale_decrements_batches_fifo(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product(stock: 0);
        // Relative future dates keep the FIFO fixture independent of the calendar
        // (hardcoded dates become "expired" and the app rightly refuses to sell them).
        ProductBatch::create(['product_id' => $product->id, 'batch_number' => 'OLD', 'expiry_date' => now()->addDays(30)->toDateString(), 'quantity' => 10]);
        ProductBatch::create(['product_id' => $product->id, 'batch_number' => 'NEW', 'expiry_date' => now()->addMonths(6)->toDateString(), 'quantity' => 10]);
        // Product aggregate mirrors the batches (so availableAt passes).
        $product->adjustStock(20, 'restock', 'seed', null, null);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 12]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $old = ProductBatch::where('product_id', $product->id)->where('batch_number', 'OLD')->first();
        $new = ProductBatch::where('product_id', $product->id)->where('batch_number', 'NEW')->first();
        // FIFO: oldest expiry (OLD) drained first.
        $this->assertSame(0, (int) $old->quantity);
        $this->assertSame(8, (int) $new->quantity);
    }

    public function test_serials_can_be_added_and_marked_sold_on_sale(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product(stock: 0);

        $r = $this->postJson("/api/v1/products/{$product->id}/serials", [
            'serial_numbers' => ['SN-001', 'SN-002', 'SN-001'],
        ]);
        $this->assertSame(2, $r->json('data.created')); // duplicate skipped
        $this->assertSame(2, (int) $product->refresh()->stock_quantity);

        Sanctum::actingAs($this->user('cashier'));
        $sale = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'serial_numbers' => ['SN-001']]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $serial = ProductSerial::where('serial_number', 'SN-001')->first();
        $this->assertSame(ProductSerial::SOLD, $serial->status);
        $this->assertNotNull($serial->pos_order_item_id);
        $this->assertSame('SN-002', ProductSerial::where('status', ProductSerial::IN_STOCK)->value('serial_number'));
    }

    public function test_cashier_cannot_add_batch_or_serial(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product();
        $this->postJson("/api/v1/products/{$product->id}/batches", ['quantity' => 1])->assertStatus(403);
        $this->postJson("/api/v1/products/{$product->id}/serials", ['serial_number' => 'X'])->assertStatus(403);
    }

    public function test_sold_serial_cannot_be_removed(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product(stock: 1);
        $serial = ProductSerial::create(['product_id' => $product->id, 'serial_number' => 'SOLD-1', 'status' => ProductSerial::SOLD]);

        $this->deleteJson("/api/v1/serials/{$serial->id}")->assertStatus(409);
    }

    public function test_batch_endpoints_are_gated_by_the_batches_module(): void
    {
        // A vertical without `batches` (restaurant) is blocked; a batch-enabled
        // vertical (medical) is allowed.
        \App\Models\Setting::set('business_type', 'restaurant');
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product();

        $this->postJson("/api/v1/products/{$product->id}/batches", ['quantity' => 1])->assertStatus(403);
        $this->getJson("/api/v1/products/{$product->id}/batches")->assertStatus(403);

        \App\Models\Setting::set('business_type', 'medical');
        $this->postJson("/api/v1/products/{$product->id}/batches", [
            'batch_number' => 'B-GATE', 'expiry_date' => '2027-06-30', 'quantity' => 5,
        ])->assertStatus(201);
    }
}
