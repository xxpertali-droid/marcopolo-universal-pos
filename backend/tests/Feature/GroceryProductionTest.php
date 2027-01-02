<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Category;
use App\Models\Customer;
use App\Models\GroceryBundle;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Setting;
use App\Models\Unit;
use App\Models\User;
use App\Services\Grocery\ScaleManager;
use App\Services\Grocery\WeightBarcodeService;
use App\Services\UnitConversionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Grocery production-hardening coverage: unit conversion, weight-embedded
 * barcodes, scale contract, fractional purchase/sale, FEFO batches, refunds,
 * spoilage, bundles, transfers and grocery reports.
 */
class GroceryProductionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'grocery');
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Grocery Admin',
            'email' => 'gp-admin-'.substr(md5(uniqid('', true)), 0, 12).'@local.test',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 12),
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Grocery Cashier',
            'email' => 'gp-cashier-'.substr(md5(uniqid('', true)), 0, 12).'@local.test',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 12),
            'password' => Hash::make('password123'),
            'role' => 'cashier',
            'status' => 'active',
        ]);
    }

    private function category(): Category
    {
        $suffix = substr(md5(uniqid('', true)), 0, 12);

        return Category::create(['name' => 'Fresh-'.$suffix, 'slug' => 'fresh-'.$suffix, 'business_type' => 'grocery']);
    }

    private function unit(string $name, string $symbol): Unit
    {
        return Unit::create(['name' => $name, 'symbol' => $symbol, 'business_type' => 'grocery']);
    }

    private function product(array $overrides = []): Product
    {
        $cat = $this->category();
        $kg = $this->unit('Kg-'.substr(md5(uniqid('', true)), 0, 6), 'kg');

        return Product::create(array_merge([
            'category_id' => $cat->id,
            'unit_id' => $kg->id,
            'business_type' => 'grocery',
            'name' => 'Item-'.substr(md5(uniqid('', true)), 0, 8),
            'sku' => 'SKU-'.substr(md5(uniqid('', true)), 0, 12),
            'selling_price' => 200,
            'purchase_price' => 120,
            'stock_quantity' => 10,
            'is_weighable' => true,
            'is_loose' => true,
            'is_active' => true,
        ], $overrides));
    }

    public function test_unit_conversions_are_exact_and_dimension_checked(): void
    {
        $svc = app(UnitConversionService::class);

        $this->assertEqualsWithDelta(1500.0, $svc->convert(1.5, 'kg', 'g'), 0.0001);
        $this->assertEqualsWithDelta(0.75, $svc->convert(750, 'ml', 'l'), 0.0001);
        $this->assertEqualsWithDelta(24.0, $svc->convert(2, 'dozen', 'pc'), 0.0001);
        $this->assertEqualsWithDelta(1.0, $svc->convert(1, 'carton', 'carton'), 0.0001);

        // Custom conversion: 1 carton = 24 pc.
        $this->assertEqualsWithDelta(72.0, $svc->convert(3, 'carton', 'pc', ['carton' => 24]), 0.0001);

        $this->expectException(\InvalidArgumentException::class);
        $svc->convert(1, 'kg', 'litre');
    }

    public function test_decimal_precision_is_configurable_without_rounding_drift(): void
    {
        Setting::set('quantity_precision', '2');
        $svc = app(UnitConversionService::class);

        $this->assertSame(2, $svc->precision());
        $this->assertSame(0.33, $svc->rounded(0.3333));
        $this->assertEqualsWithDelta(1.23, $svc->convert(1.2345, 'kg', 'kg'), 0.0001);

        Setting::set('quantity_precision', '3');
        $this->assertSame(3, $svc->precision());
        $this->assertEqualsWithDelta(1.234, $svc->convert(1.2345, 'kg', 'kg'), 0.0001);
    }

    public function test_weight_embedded_barcode_parses_plu_and_weight(): void
    {
        $svc = app(WeightBarcodeService::class);
        // prefix 20 + PLU 01234 + value 00150 (grams) + check digit 7
        $parsed = $svc->parse('2001234001507');

        $this->assertTrue($parsed['is_weight_barcode']);
        $this->assertSame('01234', $parsed['plu']);
        $this->assertEqualsWithDelta(0.15, $parsed['weight'], 0.0001);
        $this->assertSame('kg', $parsed['weight_unit']);

        // A normal EAN-13 is not treated as a weight barcode.
        $normal = $svc->parse('8901234567890');
        $this->assertFalse($normal['is_weight_barcode']);
    }

    public function test_product_lookup_resolves_weight_barcode_to_plu_product(): void
    {
        $product = $this->product(['plu' => '01234']);
        Sanctum::actingAs($this->cashier());

        $r = $this->getJson('/api/v1/products/lookup?code=2001234001507')->assertOk()->json('data');

        $this->assertSame($product->id, $r['id']);
        $this->assertEqualsWithDelta(0.15, $r['weight_barcode']['weight'], 0.0001);
        $this->assertTrue($r['weighable']);
    }

    public function test_scale_contract_never_fakes_hardware(): void
    {
        $scales = app(ScaleManager::class);

        $manual = $scales->driver('manual');
        $this->assertTrue($manual->available());
        $this->assertSame('manual', $manual->key());

        $serial = $scales->driver('serial');
        $this->assertFalse($serial->available(), 'Serial scale must not claim availability without hardware.');

        Sanctum::actingAs($this->admin());
        $this->postJson('/api/v1/grocery/scales/read', ['driver' => 'serial'])
            ->assertStatus(422);

        $this->postJson('/api/v1/grocery/scales/read', ['driver' => 'manual', 'manual_weight' => 1.25])
            ->assertOk()
            ->assertJsonPath('data.weight_kg', 1.25);
    }

    public function test_fractional_purchase_by_weight_creates_batch_and_stock(): void
    {
        Sanctum::actingAs($this->admin());
        $supplier = \App\Models\Supplier::create(['name' => 'Fresh Co '.substr(md5(uniqid('', true)), 0, 6), 'phone' => '+1000'.substr(md5(uniqid('', true)), 0, 8)]);
        $product = $this->product(['stock_quantity' => 2.5]);

        $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 3.75,
                'unit_cost' => 100,
                'expiry_date' => now()->addDays(10)->toDateString(),
                'batch_number' => 'LOT-1',
            ]],
            'paid_amount' => 0,
        ])->assertStatus(201);

        $this->assertEqualsWithDelta(6.25, (float) $product->fresh()->stock_quantity, 0.0001);
        $this->assertDatabaseHas('product_batches', [
            'product_id' => $product->id,
            'batch_number' => 'LOT-1',
            'quantity' => 3.75,
        ]);
    }

    public function test_fefo_sale_consumes_earliest_expiry_and_refund_restores_exact_lots(): void
    {
        $product = $this->product(['stock_quantity' => 10]);
        $early = ProductBatch::create([
            'product_id' => $product->id, 'batch_number' => 'EARLY', 'quantity' => 2,
            'expiry_date' => now()->addDays(3), 'cost_price' => 100,
        ]);
        $late = ProductBatch::create([
            'product_id' => $product->id, 'batch_number' => 'LATE', 'quantity' => 8,
            'expiry_date' => now()->addDays(30), 'cost_price' => 110,
        ]);

        Sanctum::actingAs($this->cashier());
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'weight' => 3]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');

        // 3 kg: 2 from EARLY + 1 from LATE.
        $this->assertEqualsWithDelta(0, (float) $early->fresh()->quantity, 0.0001);
        $this->assertEqualsWithDelta(7, (float) $late->fresh()->quantity, 0.0001);
        $this->assertEqualsWithDelta(7, (float) $product->fresh()->stock_quantity, 0.0001);

        // Refund restores the split back to each original lot.
        Sanctum::actingAs($this->admin());
        $this->postJson("/api/v1/orders/{$order['id']}/refund")->assertOk();

        $this->assertEqualsWithDelta(2, (float) $early->fresh()->quantity, 0.0001);
        $this->assertEqualsWithDelta(8, (float) $late->fresh()->quantity, 0.0001);
        $this->assertEqualsWithDelta(10, (float) $product->fresh()->stock_quantity, 0.0001);
    }

    public function test_expired_batch_is_never_sold(): void
    {
        $product = $this->product(['stock_quantity' => 5, 'expiry_date' => null]);
        ProductBatch::create([
            'product_id' => $product->id, 'batch_number' => 'OLD', 'quantity' => 5,
            'expiry_date' => now()->subDay(), 'cost_price' => 100,
        ]);

        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(422);
    }

    public function test_grams_weight_sale_converts_to_product_base_unit(): void
    {
        $product = $this->product(['stock_quantity' => 5, 'selling_price' => 400]);
        Sanctum::actingAs($this->cashier());

        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'weight' => 250, 'weight_unit' => 'g']],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');

        $item = $order['items'][0];
        $this->assertEqualsWithDelta(100.0, (float) $item['line_total'], 0.01); // 0.25 kg × 400
        $this->assertEqualsWithDelta(0.25, (float) $item['weight_kg'], 0.0001);
        $this->assertEqualsWithDelta(4.75, (float) $product->fresh()->stock_quantity, 0.0001);
    }

    public function test_spoilage_deducts_batch_and_aggregate_stock(): void
    {
        $product = $this->product(['stock_quantity' => 10]);
        $batch = ProductBatch::create([
            'product_id' => $product->id, 'batch_number' => 'B1', 'quantity' => 10,
            'expiry_date' => now()->addDays(5), 'cost_price' => 100,
        ]);

        Sanctum::actingAs($this->admin());
        $this->postJson('/api/v1/wastages', [
            'product_id' => $product->id,
            'quantity' => 1.25,
            'reason' => 'Spoiled tomatoes',
            'spoilage_type' => 'spoilage',
        ])->assertStatus(201);

        $this->assertEqualsWithDelta(8.75, (float) $product->fresh()->stock_quantity, 0.0001);
        $this->assertEqualsWithDelta(8.75, (float) $batch->fresh()->quantity, 0.0001);
    }

    public function test_fractional_stock_transfer_between_warehouse_and_branch(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product(['stock_quantity' => 10]);
        $branch = Branch::create(['name' => 'Main-'.substr(md5(uniqid('', true)), 0, 6), 'code' => 'B'.substr(md5(uniqid('', true)), 0, 8), 'is_warehouse' => true]);

        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id,
            'to_branch_id' => $branch->id,
            'quantity' => 2.5,
        ])->assertStatus(201);

        $this->assertEqualsWithDelta(10, (float) $product->fresh()->stock_quantity, 0.0001);
        $this->assertEqualsWithDelta(2.5, (float) BranchStock::where('branch_id', $branch->id)->where('product_id', $product->id)->value('quantity'), 0.0001);
    }

    public function test_fractional_stock_count_variance(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product(['stock_quantity' => 10]);

        $countId = $this->postJson('/api/v1/stock-counts')->json('data.id');
        $item = collect($this->getJson("/api/v1/stock-counts/{$countId}")->json('data.items'))
            ->firstWhere('product_id', $product->id);

        $this->patchJson("/api/v1/stock-counts/{$countId}/items/{$item['id']}", ['counted_quantity' => 9.25])
            ->assertOk();

        $refreshed = collect($this->getJson("/api/v1/stock-counts/{$countId}")->json('data.items'))
            ->firstWhere('product_id', $product->id);
        $this->assertEqualsWithDelta(-0.75, (float) $refreshed['variance'], 0.0001);

        $this->postJson("/api/v1/stock-counts/{$countId}/complete")->assertOk();
        $this->assertEqualsWithDelta(9.25, (float) $product->fresh()->stock_quantity, 0.0001);
    }

    public function test_grocery_bundle_sale_deducts_component_stock(): void
    {
        $rice = $this->product(['stock_quantity' => 10]);
        $dal = $this->product(['stock_quantity' => 10]);

        Sanctum::actingAs($this->admin());
        $bundle = $this->postJson('/api/v1/grocery/bundles', [
            'name' => 'Ramadan Pack',
            'price' => 500,
            'items' => [
                ['product_id' => $rice->id, 'quantity' => 1],
                ['product_id' => $dal->id, 'quantity' => 2],
            ],
        ])->assertStatus(201)->json('data');

        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $rice->id, 'quantity' => 0.001]], // tiny line to keep order valid
            'bundles' => [['bundle_id' => $bundle['id'], 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $this->assertEqualsWithDelta(8.999, (float) $rice->fresh()->stock_quantity, 0.0001);
        $this->assertEqualsWithDelta(8, (float) $dal->fresh()->stock_quantity, 0.0001);
    }

    public function test_grocery_reports_endpoints_return_real_data(): void
    {
        $product = $this->product(['stock_quantity' => 10, 'selling_price' => 100, 'purchase_price' => 60]);
        ProductBatch::create([
            'product_id' => $product->id, 'batch_number' => 'EXP', 'quantity' => 1,
            'expiry_date' => now()->subDays(2), 'cost_price' => 60,
        ]);
        ProductBatch::create([
            'product_id' => $product->id, 'batch_number' => 'FRESH', 'quantity' => 10,
            'expiry_date' => now()->addDays(20), 'cost_price' => 60,
        ]);

        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'weight' => 1.5]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        Sanctum::actingAs($this->admin());
        $weight = $this->getJson('/api/v1/grocery/reports/weight-sales')->assertOk()->json('data.items');
        $this->assertNotEmpty($weight);
        $this->assertEqualsWithDelta(1.5, (float) $weight[0]['weight_sold'], 0.0001);

        $profit = $this->getJson('/api/v1/grocery/reports/profitability')->assertOk()->json('data');
        $this->assertGreaterThan(0, $profit['summary']['revenue']);

        $this->getJson('/api/v1/grocery/reports/expiry-loss')->assertOk();
        $this->getJson('/api/v1/grocery/reports/inventory-valuation')->assertOk();
        $this->getJson('/api/v1/grocery/reports/category-sales')->assertOk();
        $this->getJson('/api/v1/grocery/reports/daily-sales')->assertOk();
        $this->getJson('/api/v1/grocery/reports/spoilage')->assertOk();
        $this->getJson('/api/v1/grocery/reports/stock-movement')->assertOk();
        $this->getJson('/api/v1/grocery/reports/supplier-performance')->assertOk();
        $this->getJson('/api/v1/grocery/reports/purchase-price-changes')->assertOk();
    }

    public function test_daily_price_and_deposit_packaging_workflows(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product(['selling_price' => 100, 'purchase_price' => 70]);
        $customer = Customer::create(['name' => 'Grocery Customer', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 12)]);

        $this->postJson('/api/v1/grocery/daily-prices', [
            'product_id' => $product->id,
            'purchase_price' => 75,
            'selling_price' => 110,
        ])->assertStatus(201);

        $this->assertEqualsWithDelta(110, (float) $product->fresh()->selling_price, 0.001);

        $packaging = $this->postJson('/api/v1/grocery/packaging', [
            'name' => 'Milk Crate',
            'packaging_type' => 'crate',
            'deposit_amount' => 250,
        ])->assertStatus(201)->json('data');

        $deposit = $this->postJson('/api/v1/grocery/deposits', [
            'customer_id' => $customer->id,
            'deposit_packaging_id' => $packaging['id'],
            'quantity' => 2,
        ])->assertStatus(201)->json('data');

        $this->assertEqualsWithDelta(500, (float) $deposit['deposit_amount'], 0.01);

        $this->postJson("/api/v1/grocery/deposits/{$deposit['id']}/return")->assertOk();
    }

    public function test_shopping_list_workflow(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product();

        $list = $this->postJson('/api/v1/grocery/shopping-lists', [
            'name' => 'Weekly Ration',
            'items' => [['product_id' => $product->id, 'quantity' => 2.5]],
        ])->assertStatus(201)->json('data');

        $this->assertCount(1, $list['items']);
        $this->getJson('/api/v1/grocery/shopping-lists')->assertOk();
    }

    public function test_grocery_home_delivery_order_creates_delivery_record(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product(['stock_quantity' => 10]);

        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'order_type' => 'delivery',
            'delivery_address' => 'House 12, Street 4, Karachi',
            'delivery_phone' => '+923001234567',
            'delivery_customer_name' => 'Ali Raza',
            'delivery_charge' => 150,
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');

        $this->assertSame('delivery', $order['order_type']);
        $this->assertEqualsWithDelta(150, (float) $order['delivery_charge'], 0.01);

        $delivery = $this->postJson('/api/v1/deliveries', [
            'pos_order_id' => $order['id'],
            'source' => 'pos',
            'delivery_address' => 'House 12, Street 4, Karachi',
        ])->assertStatus(201)->json('data');

        $this->assertSame($order['id'], $delivery['pos_order_id']);
        $this->assertDatabaseHas('deliveries', ['pos_order_id' => $order['id'], 'status' => 'pending']);
    }

    public function test_delivery_creation_rejects_another_business_order(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product(['stock_quantity' => 5]);

        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'order_type' => 'delivery',
            'delivery_address' => 'House 1',
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');

        // Switch to a different business: the grocery order must be unreachable.
        Setting::set('business_type', 'restaurant');
        $this->postJson('/api/v1/deliveries', ['pos_order_id' => $order['id']])
            ->assertStatus(403);
    }

    public function test_weight_barcode_sale_through_pos_payload(): void
    {
        Sanctum::actingAs($this->cashier());
        $product = $this->product(['plu' => '09999', 'stock_quantity' => 5, 'selling_price' => 300]);

        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'weight' => 0.5, 'weight_unit' => 'kg']],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');

        $this->assertEqualsWithDelta(150, (float) $order['items'][0]['line_total'], 0.01);
        $this->assertEqualsWithDelta(4.5, (float) $product->fresh()->stock_quantity, 0.0001);
    }

    public function test_fractional_held_order_preserves_weight(): void
    {
        Sanctum::actingAs($this->cashier());
        $product = $this->product(['stock_quantity' => 5, 'selling_price' => 200]);

        $held = $this->postJson('/api/v1/held-orders', [
            'items' => [['product_id' => $product->id, 'weight' => 1.25, 'weight_unit' => 'kg']],
        ])->assertStatus(201)->json('data');

        $this->assertEqualsWithDelta(1.25, (float) $held['items'][0]['quantity'], 0.0001);
        // Subtotal 1.25 kg × 200 = 250; the default tax rate (8.75%) applies on top.
        $this->assertEqualsWithDelta(250, (float) $held['subtotal'], 0.01);
        $this->assertEqualsWithDelta(round(250 * (1 + Setting::taxRate()), 2), (float) $held['total'], 0.01);
    }
}
