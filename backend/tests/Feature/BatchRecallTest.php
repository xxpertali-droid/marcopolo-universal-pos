<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Batch recall / quarantine (pharmacy): a recalled lot can never be sold again
 * and its remaining units leave the aggregate stock. FEFO drains only sellable
 * (non-recalled, non-expired) lots.
 */
class BatchRecallTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@br.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function product(int $stock = 0): Product
    {
        return Product::create([
            'category_id' => Category::create(['name' => 'Cat-'.substr(md5(uniqid('', true)), 0, 16), 'slug' => 'c-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'Med '.substr(md5(uniqid('', true)), 0, 6), 'sku' => 'MED-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 50, 'purchase_price' => 30,
            'stock_quantity' => $stock, 'low_stock_threshold' => 1, 'is_active' => true,
        ]);
    }

    public function test_recalling_a_batch_quarantines_units_and_removes_them_from_stock(): void
    {
        Setting::set('business_type', 'medical');
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product();

        $b = $this->postJson("/api/v1/products/{$product->id}/batches", [
            'batch_number' => 'LOT-BAD', 'expiry_date' => now()->addYear()->toDateString(), 'quantity' => 20,
        ])->assertStatus(201)->json('data');
        $this->assertSame(20, (int) $product->refresh()->stock_quantity);

        $recalled = $this->postJson("/api/v1/batches/{$b['id']}/recall", ['reason' => 'Manufacturer recall'])
            ->assertOk()
            ->json('data');

        $this->assertNotNull($recalled['recalled_at']);
        $this->assertSame('Manufacturer recall', $recalled['recall_reason']);
        $this->assertSame(0, (int) $recalled['quantity']);
        // The quarantined units left the aggregate stock.
        $this->assertSame(0, (int) $product->refresh()->stock_quantity);

        // Batch list exposes the recall flag.
        $list = $this->getJson("/api/v1/products/{$product->id}/batches")->assertOk()->json('data');
        $this->assertTrue($list[0]['is_recalled']);
    }

    public function test_recalled_batch_is_never_sold_even_when_other_stock_covers_the_sale(): void
    {
        Setting::set('business_type', 'medical');
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product();
        $product->adjustStock(30, 'restock', 'seed', null, null);

        $bad = ProductBatch::create(['product_id' => $product->id, 'batch_number' => 'BAD', 'expiry_date' => now()->addMonth()->toDateString(), 'quantity' => 10, 'recalled_at' => now(), 'recall_reason' => 'recall']);
        ProductBatch::create(['product_id' => $product->id, 'batch_number' => 'OK', 'expiry_date' => now()->addYear()->toDateString(), 'quantity' => 20]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        // The recalled lot was untouched; the sale drained the sellable lot.
        $this->assertSame(10, (int) $bad->refresh()->quantity);
        $ok = ProductBatch::where('batch_number', 'OK')->first();
        $this->assertSame(15, (int) $ok->quantity);
    }

    public function test_sale_is_refused_when_only_a_recalled_lot_exists(): void
    {
        Setting::set('business_type', 'medical');
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product();
        $product->adjustStock(10, 'restock', 'seed', null, null);

        ProductBatch::create(['product_id' => $product->id, 'batch_number' => 'ONLY', 'expiry_date' => now()->addYear()->toDateString(), 'quantity' => 10, 'recalled_at' => now()]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(422);
    }

    public function test_unrecall_restores_the_lot_to_the_sellable_pool(): void
    {
        Setting::set('business_type', 'medical');
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product();
        $b = ProductBatch::create(['product_id' => $product->id, 'batch_number' => 'L1', 'expiry_date' => now()->addYear()->toDateString(), 'quantity' => 10, 'recalled_at' => now()]);

        $this->postJson("/api/v1/batches/{$b->id}/unrecall", ['quantity' => 10])
            ->assertOk();

        $fresh = $b->fresh();
        $this->assertNull($fresh->recalled_at);
        $this->assertSame(10, (int) $fresh->quantity);
        $this->assertSame(10, (int) $product->refresh()->stock_quantity);
    }

    public function test_recall_is_business_isolated(): void
    {
        Setting::set('business_type', 'medical');
        $product = $this->product();
        $b = ProductBatch::create(['product_id' => $product->id, 'batch_number' => 'L2', 'quantity' => 5]);

        // Switch to a non-medical vertical — the batch belongs to a product that
        // is now foreign (the product was created untagged, so tag it medical).
        $product->update(['business_type' => 'medical']);
        Setting::set('business_type', 'retail');

        Sanctum::actingAs($this->user('admin'));
        $this->postJson("/api/v1/batches/{$b->id}/recall")->assertStatus(403);
    }
}
