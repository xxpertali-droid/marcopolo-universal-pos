<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Prescription;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductSerial;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Cross-vertical safety invariants that the strict directive requires:
 *  - an expired product (product-level expiry_date) is never sold;
 *  - a batch-tracked product never falls back to aggregate stock when its
 *    non-expired lot pool cannot cover the sale (an expired batch is never sold);
 *  - FEFO: non-expired lots are drained oldest-expiry-first.
 */
class ExpirySafetyTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@es.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function product(array $attrs = []): Product
    {
        return Product::create(array_merge([
            'category_id' => Category::create(['name' => 'Cat-'.substr(md5(uniqid('', true)), 0, 16), 'slug' => 'c-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'Perishable', 'sku' => 'EXP-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 50, 'purchase_price' => 30,
            'stock_quantity' => 100, 'low_stock_threshold' => 1, 'is_active' => true,
        ], $attrs));
    }

    public function test_expired_product_level_expiry_is_never_sold(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product(['expiry_date' => now()->subDay()->toDateString()]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(422)
            ->assertJsonPath('message', "\"{$product->name}\" is expired and cannot be sold.");
    }

    public function test_future_product_level_expiry_sells_normally(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product(['expiry_date' => now()->addYear()->toDateString()]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $this->assertSame(98, (int) $product->refresh()->stock_quantity);
    }

    public function test_all_expired_batches_never_fall_back_to_aggregate_stock(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product();
        ProductBatch::create(['product_id' => $product->id, 'batch_number' => 'OLD', 'expiry_date' => now()->subDay()->toDateString(), 'quantity' => 30]);
        // Aggregate still reflects the (expired) lots so the availability gate passes.
        $product->adjustStock(30, 'restock', 'seed', null, null);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
            'payment_method' => 'cash',
        ])->assertStatus(422);
    }

    public function test_batch_tracked_sale_drains_oldest_expiry_first_fefo(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product(['stock_quantity' => 0]);
        ProductBatch::create(['product_id' => $product->id, 'batch_number' => 'OLD', 'expiry_date' => now()->addMonth()->toDateString(), 'quantity' => 10]);
        ProductBatch::create(['product_id' => $product->id, 'batch_number' => 'NEW', 'expiry_date' => now()->addYear()->toDateString(), 'quantity' => 10]);
        $product->adjustStock(20, 'restock', 'seed', null, null);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 12]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $old = ProductBatch::where('product_id', $product->id)->where('batch_number', 'OLD')->first();
        $new = ProductBatch::where('product_id', $product->id)->where('batch_number', 'NEW')->first();
        $this->assertSame(0, (int) $old->quantity, 'oldest-expiry lot should drain first');
        $this->assertSame(8, (int) $new->quantity);
    }

    public function test_non_expired_batches_cover_only_non_expired_portion(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product(['stock_quantity' => 0]);
        ProductBatch::create(['product_id' => $product->id, 'batch_number' => 'OK', 'expiry_date' => now()->addMonth()->toDateString(), 'quantity' => 4]);
        $product->adjustStock(4, 'restock', 'seed', null, null);

        // Requesting more than the only non-expired lot holds -> refused.
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
            'payment_method' => 'cash',
        ])->assertStatus(422);
    }

    public function test_prescription_required_medicine_without_prescription_is_refused(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product(['prescription_required' => true]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(422)
            ->assertJsonPath('message', "\"{$product->name}\" requires a prescription that includes it.");
    }

    public function test_prescription_required_medicine_with_matching_prescription_sells(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product(['prescription_required' => true]);
        $rx = Prescription::create([
            'patient_name' => 'Patient', 'status' => 'pending',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
            'prescription_id' => $rx->id,
        ])->assertStatus(201);

        $this->assertSame('dispensed', $rx->refresh()->status);
    }

    public function test_prescription_required_medicine_with_non_matching_prescription_is_refused(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product(['prescription_required' => true]);
        $other = $this->product(['name' => 'Other']);
        $rx = Prescription::create([
            'patient_name' => 'Patient', 'status' => 'pending',
            'items' => [['product_id' => $other->id, 'quantity' => 1]],
        ]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
            'prescription_id' => $rx->id,
        ])->assertStatus(422);
    }

    public function test_refund_resets_sold_serial_to_available(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product(['stock_quantity' => 0]);
        $this->postJson("/api/v1/products/{$product->id}/serials", [
            'serial_numbers' => ['SN-RET-001'],
        ])->assertStatus(201);

        Sanctum::actingAs($this->user('cashier'));
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'serial_numbers' => ['SN-RET-001']]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');

        $serial = ProductSerial::where('serial_number', 'SN-RET-001')->first();
        $this->assertSame(ProductSerial::SOLD, $serial->status);

        // Refund the sale -> serial returns to available stock (re-sellable).
        // Refunds are a manager/admin action, so act as admin for this call.
        Sanctum::actingAs($this->user('admin'));
        $this->postJson("/api/v1/orders/{$order['id']}/refund", ['reason' => 'Returned'])
            ->assertStatus(200);

        $serial = $serial->refresh();
        $this->assertSame(ProductSerial::IN_STOCK, $serial->status);
        $this->assertNull($serial->pos_order_item_id);
    }

    public function test_duplicate_variant_sku_for_same_product_is_rejected(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product();

        $this->postJson("/api/v1/products/{$product->id}/variants", [
            'name' => 'Red / M', 'sku' => 'VAR-SKU-1', 'stock_quantity' => 5,
        ])->assertStatus(201);

        $this->postJson("/api/v1/products/{$product->id}/variants", [
            'name' => 'Blue / L', 'sku' => 'VAR-SKU-1', 'stock_quantity' => 5,
        ])->assertStatus(422);
    }

    public function test_duplicate_size_color_cell_in_variant_matrix_is_rejected(): void
    {
        Setting::set('business_type', 'garments');
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product();

        $this->postJson("/api/v1/garments/products/{$product->id}/variant-matrix", [
            'sizes' => ['M', 'L'], 'colors' => ['Red'],
            'cells' => [
                ['size' => 'M', 'color' => 'Red', 'stock' => 2],
                ['size' => 'M', 'color' => 'Red', 'stock' => 3],
            ],
        ])->assertStatus(422);
    }

    public function test_duplicate_barcode_in_variant_matrix_is_rejected(): void
    {
        Setting::set('business_type', 'garments');
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product();

        $this->postJson("/api/v1/garments/products/{$product->id}/variant-matrix", [
            'sizes' => ['M', 'L'], 'colors' => ['Red'],
            'cells' => [
                ['size' => 'M', 'color' => 'Red', 'stock' => 2, 'barcode' => 'GAR-BAR-1'],
                ['size' => 'L', 'color' => 'Red', 'stock' => 3, 'barcode' => 'GAR-BAR-1'],
            ],
        ])->assertStatus(422);
    }
}
