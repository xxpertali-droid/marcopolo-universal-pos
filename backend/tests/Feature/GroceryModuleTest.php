<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Setting;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Grocery Store vertical module: weighable / loose sales, multi-unit pricing,
 * bulk price updates, customer khata (ration) ledger, expiry tracking and
 * fast/slow moving reports. All product work is scoped to the grocery type and
 * the routes are gated by the `grocery_store` module flag.
 */
class GroceryModuleTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Grocery Admin',
            'email' => 'grocery-admin@local.test',
            'phone' => '+1000009001',
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Grocery Cashier',
            'email' => 'grocery-cashier@local.test',
            'phone' => '+1000009002',
            'password' => Hash::make('password123'),
            'role' => 'cashier',
            'status' => 'active',
        ]);
    }

    private function category(): Category
    {
        $suffix = substr(md5(uniqid('', true)), 0, 16);
        return Category::create(['name' => 'Staples-'.$suffix, 'slug' => 'staples-'.$suffix, 'business_type' => 'grocery']);
    }

    private function unit(string $name, string $symbol): Unit
    {
        return Unit::create(['name' => $name, 'symbol' => $symbol, 'business_type' => 'grocery']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'grocery');
    }

    public function test_weighable_sale_prices_by_weight_and_decrements_kg(): void
    {
        $cat = $this->category();
        $kg = $this->unit('Kg', 'kg');

        // 200 = price per kg, stock 10 kg.
        $product = Product::create([
            'category_id' => $cat->id,
            'unit_id' => $kg->id,
            'business_type' => 'grocery',
            'name' => 'Rice', 'sku' => 'RICE-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 200, 'purchase_price' => 150,
            'stock_quantity' => 10, 'is_weighable' => true, 'is_loose' => true,
        ]);

        Sanctum::actingAs($this->cashier());
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'weight' => 2.5]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');

        $item = $order['items'][0];
        $this->assertEquals(500, round((float) $item['line_total'], 2));   // 2.5 kg × 200
        $this->assertEquals(2.5, (float) $item['weight_kg']);
        $this->assertEquals(2.5, (float) $item['quantity']);               // base = kg
        $this->assertEquals(7.5, (float) $product->fresh()->stock_quantity); // 10 - 2.5 kg
    }

    public function test_multi_unit_sale_converts_to_base_and_prices_per_unit(): void
    {
        $cat = $this->category();
        $pc = $this->unit('Piece', 'pc');
        $dozen = $this->unit('Dozen', 'doz');

        $product = Product::create([
            'category_id' => $cat->id,
            'unit_id' => $pc->id,
            'business_type' => 'grocery',
            'name' => 'Eggs', 'sku' => 'EGG-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 20, 'purchase_price' => 15,
            'stock_quantity' => 100,
        ]);
        $pu = ProductUnit::create([
            'product_id' => $product->id, 'unit_id' => $dozen->id,
            'conversion_factor' => 12, 'price' => 240, 'is_default' => true,
        ]);

        Sanctum::actingAs($this->cashier());
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'product_unit_id' => $pu->id]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');

        $item = $order['items'][0];
        $this->assertEquals(480, round((float) $item['line_total'], 2));  // 2 dozen × 240
        $this->assertEquals(24, (float) $item['quantity']);                // 2 × 12 base pieces
        $this->assertEquals(2, (float) $item['unit_quantity']);
        $this->assertEquals(76, (float) $product->fresh()->stock_quantity);
    }

    public function test_is_loose_persists_on_product(): void
    {
        $cat = $this->category();
        $kg = $this->unit('Kg', 'kg');

        Sanctum::actingAs($this->admin());
        $product = $this->postJson('/api/v1/products', [
            'category_id' => $cat->id,
            'unit_id' => $kg->id,
            'name' => 'Sugar', 'sku' => 'SUG-'.substr(md5(uniqid('', true)), 0, 16),
            'purchase_price' => 100, 'selling_price' => 130,
            'stock_quantity' => 0,
            'is_weighable' => true, 'is_loose' => true, 'weight_value' => 1,
        ])->assertStatus(201)->json('data');

        $this->assertTrue($product['is_loose']);
        $this->assertDatabaseHas('products', ['id' => $product['id'], 'is_loose' => true]);
    }

    public function test_bulk_price_update_previews_then_applies(): void
    {
        $cat = $this->category();
        Sanctum::actingAs($this->admin());

        $p1 = $this->postJson('/api/v1/products', [
            'category_id' => $cat->id, 'name' => 'Oil', 'sku' => 'OIL-'.substr(md5(uniqid('', true)), 0, 16),
            'purchase_price' => 100, 'selling_price' => 500, 'stock_quantity' => 5,
        ])->assertStatus(201)->json('data');
        $p2 = $this->postJson('/api/v1/products', [
            'category_id' => $cat->id, 'name' => 'Flour', 'sku' => 'FLO-'.substr(md5(uniqid('', true)), 0, 16),
            'purchase_price' => 100, 'selling_price' => 1000, 'stock_quantity' => 5,
        ])->assertStatus(201)->json('data');

        // Preview: no persistence yet.
        $preview = $this->postJson('/api/v1/grocery/bulk-price-update', [
            'category_id' => $cat->id, 'method' => 'percent', 'value' => 10, 'preview' => true,
        ])->assertOk()->json('data');

        $this->assertTrue($preview['applied'] === false);
        $this->assertCount(2, $preview['products']);
        $byId = collect($preview['products'])->keyBy('product_id');
        $this->assertEquals(550, $byId[$p1['id']]['new_price']);   // 500 × 1.1
        $this->assertEquals(500, (float) Product::find($p1['id'])->selling_price); // unchanged

        // Apply: persisted.
        $apply = $this->postJson('/api/v1/grocery/bulk-price-update', [
            'product_ids' => [$p1['id'], $p2['id']], 'method' => 'fixed', 'value' => -50, 'preview' => false,
        ])->assertOk()->json('data');

        $this->assertTrue($apply['applied']);
        $this->assertEquals(450, (float) Product::find($p1['id'])->selling_price);
        $this->assertEquals(950, (float) Product::find($p2['id'])->selling_price);
    }

    public function test_khata_statement_and_outstanding(): void
    {
        $customer = Customer::create(['name' => 'Ration Customer', 'phone' => '+1000001111']);

        // A credit sale posts a charge (khata) ledger row.
        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $this->stockProduct()->id, 'quantity' => 1]],
            'payment_method' => 'credit', 'customer_id' => $customer->id,
        ])->assertStatus(201);

        $this->assertTrue(CustomerLedgerEntry::where('customer_id', $customer->id)->where('type', 'sale')->exists());

        // Monthly statement shows the outstanding balance.
        $statement = $this->getJson("/api/v1/grocery/khata/{$customer->id}/statement?month=".now()->format('Y-m'))
            ->assertOk()->json('data');
        $this->assertGreaterThan(0, $statement['closing_balance']);
        $this->assertSame($statement['closing_balance'], $statement['outstanding']);
        $this->assertNotEmpty($statement['entries']);

        // Outstanding list includes the customer.
        $outstanding = $this->getJson('/api/v1/grocery/khata/outstanding')->assertOk()->json('data');
        $this->assertContains($customer->id, collect($outstanding)->pluck('customer_id')->all());
    }

    /**
     * The khata (outstanding) list is scoped to the grocery business: a customer
     * explicitly tagged to another vertical never appears, while untagged
     * (legacy) customers keep working.
     */
    public function test_khata_outstanding_is_business_scoped(): void
    {
        $mine = Customer::create(['name' => 'Grocery Ration', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16), 'business_type' => 'grocery']);
        $theirs = Customer::create(['name' => 'Restaurant Tab', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16), 'business_type' => 'restaurant']);

        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $this->stockProduct()->id, 'quantity' => 1]],
            'payment_method' => 'credit', 'customer_id' => $mine->id,
        ])->assertStatus(201);

        // A ledger charge exists for the foreign customer too, but it must not list.
        CustomerLedgerEntry::create([
            'customer_id' => $theirs->id, 'type' => 'sale', 'amount' => 50,
            'balance_after' => 50, 'description' => 'foreign charge',
        ]);

        $ids = collect($this->getJson('/api/v1/grocery/khata/outstanding')->assertOk()->json('data'))
            ->pluck('customer_id')->all();
        $this->assertContains($mine->id, $ids);
        $this->assertNotContains($theirs->id, $ids);
    }

    public function test_near_expiry_report(): void
    {
        $cat = $this->category();
        Sanctum::actingAs($this->admin());

        $soon = $this->postJson('/api/v1/products', [
            'category_id' => $cat->id, 'name' => 'Soon', 'sku' => 'SOON-'.substr(md5(uniqid('', true)), 0, 16),
            'purchase_price' => 10, 'selling_price' => 20, 'stock_quantity' => 5,
            'expiry_date' => now()->addDays(10)->toDateString(),
        ])->assertStatus(201)->json('data');

        $later = $this->postJson('/api/v1/products', [
            'category_id' => $cat->id, 'name' => 'Later', 'sku' => 'LATER-'.substr(md5(uniqid('', true)), 0, 16),
            'purchase_price' => 10, 'selling_price' => 20, 'stock_quantity' => 5,
            'expiry_date' => now()->addDays(60)->toDateString(),
        ])->assertStatus(201)->json('data');

        $near = $this->getJson('/api/v1/grocery/expiry/near-expiry?days=30')->assertOk()->json('data');
        $ids = collect($near['products'])->pluck('product_id')->all();
        $this->assertContains($soon['id'], $ids);
        $this->assertNotContains($later['id'], $ids);
    }

    public function test_movement_report_ranks_fast_movers(): void
    {
        $product = $this->stockProduct();
        $cat = $this->category();

        $fast = Product::create([
            'category_id' => $cat->id, 'business_type' => 'grocery',
            'name' => 'Fast', 'sku' => 'FAST-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 10, 'purchase_price' => 5, 'stock_quantity' => 100,
        ]);

        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $fast->id, 'quantity' => 5]],
            'payment_method' => 'cash',
        ])->assertStatus(201);
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $fast->id, 'quantity' => 3]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $report = $this->getJson('/api/v1/grocery/reports/movement?order=fast&days=30')->assertOk()->json('data');
        $this->assertEquals(8, (float) $report['items'][0]['quantity_sold']);
    }

    public function test_grocery_routes_are_universally_available(): void
    {
        Sanctum::actingAs($this->admin());

        // ISOLATED: the grocery_store module is live only for the grocery vertical,
        // so a non-grocery business (restaurant) is rejected (403).
        Setting::set('business_type', 'restaurant');
        $this->getJson('/api/v1/grocery/khata/outstanding')->assertStatus(403);
        $this->getJson('/api/v1/grocery/expiry/near-expiry')->assertStatus(403);

        Setting::set('business_type', 'grocery');
        $this->getJson('/api/v1/grocery/khata/outstanding')->assertStatus(200);
    }

    public function test_grocery_units_endpoint_is_idempotent_with_a_preexisting_piece_unit(): void
    {
        // Regression: GET /grocery/units calls ensureSystemUnits(), which used to
        // insert a second "Piece" unit (symbol `piece`) when a "Piece" unit
        // (symbol `pc`) already existed → units_name_unique → 500.
        $this->unit('Piece', 'pc');

        Sanctum::actingAs($this->admin());
        $this->getJson('/api/v1/grocery/units')->assertOk()->assertJsonPath('success', true);
        $this->assertSame(1, Unit::whereRaw('LOWER(name) = ?', ['piece'])->count());

        // Calling again is also safe (no duplicate insert).
        $this->getJson('/api/v1/grocery/units')->assertOk();
        $this->assertSame(1, Unit::whereRaw('LOWER(name) = ?', ['piece'])->count());
    }

    private function stockProduct(): Product
    {
        $cat = $this->category();
        return Product::create([
            'category_id' => $cat->id, 'business_type' => 'grocery',
            'name' => 'Stock-'.substr(md5(uniqid('', true)), 0, 16), 'sku' => 'STK-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 100, 'purchase_price' => 60, 'stock_quantity' => 50,
        ]);
    }
}
