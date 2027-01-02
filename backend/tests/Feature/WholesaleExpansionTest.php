<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Customer;
use App\Models\CustomerPriceList;
use App\Models\PosOrder;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductPriceTier;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wholesale / distribution expansion: pricing engine, credit management,
 * sales-order fulfilment (partial + backorder), returns, multi-warehouse
 * transfers, forecasting, commissions, portal and reports.
 */
class WholesaleExpansionTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'wholesale');
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Wholesale Admin', 'email' => 'wsa-'.$this->next().'@local.test', 'phone' => '+1555'.$this->next(),
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Wholesale Cashier', 'email' => 'wsc-'.$this->next().'@local.test', 'phone' => '+1666'.$this->next(),
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function next(): string
    {
        return (string) (++$this->seq);
    }

    private function product(float $retail = 100, float $wholesale = 80, float $distributor = 0, float $stock = 100, bool $batch = false): Product
    {
        $cat = \App\Models\Category::create([
            'name' => 'WSC-'.$this->next(), 'slug' => 'wsc-'.$this->next(), 'business_type' => 'wholesale',
        ]);

        return Product::create([
            'category_id' => $cat->id, 'business_type' => 'wholesale',
            'name' => 'Bulk-'.$this->next(), 'sku' => 'WSC-'.$this->next(),
            'selling_price' => $retail, 'wholesale_price' => $wholesale, 'distributor_price' => $distributor ?: null,
            'purchase_price' => $wholesale * 0.6, 'stock_quantity' => $stock,
            'tracks_stock' => true, 'batch_tracking' => $batch,
        ]);
    }

    private function customer(array $attrs = []): Customer
    {
        return Customer::create(array_merge([
            'name' => 'Customer '.$this->next(),
            'phone' => '+1777'.$this->next(),
            'business_type' => 'wholesale',
            'price_level' => 'wholesale',
        ], $attrs));
    }

    private function supplier(array $attrs = []): Supplier
    {
        return Supplier::create(array_merge([
            'name' => 'Supplier '.$this->next(),
            'phone' => '+1888'.$this->next(),
            'business_type' => 'wholesale',
            'payment_terms_days' => 30,
        ], $attrs));
    }

    private function branch(string $name, bool $warehouse = true): Branch
    {
        return Branch::create(['name' => $name.'-'.$this->next(), 'code' => 'BR'.$this->next(), 'is_warehouse' => $warehouse, 'is_active' => true]);
    }

    // ---- Pricing engine ----------------------------------------------------

    public function test_pricing_engine_resolves_tier_customer_list_bulk_and_distributor_prices(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $product = $this->product(100, 80, 60);
        $customer = $this->customer();

        // Tier: 10+ units at 70.
        $tier = $this->postJson('/api/v1/wholesale/price-tiers', [
            'product_id' => $product->id, 'price_level' => 'wholesale',
            'min_quantity' => 10, 'unit_price' => 70,
        ])->assertStatus(201)->json('data');

        $preview = $this->postJson('/api/v1/wholesale/price-preview', [
            'customer_id' => $customer->id, 'product_id' => $product->id, 'quantity' => 10,
        ])->assertOk()->json('data');
        $this->assertSame('quantity_tier', $preview['source']);
        $this->assertEquals(70, $preview['unit_price']);

        // Below the tier threshold → base wholesale price.
        $preview2 = $this->postJson('/api/v1/wholesale/price-preview', [
            'customer_id' => $customer->id, 'product_id' => $product->id, 'quantity' => 5,
        ])->assertOk()->json('data');
        $this->assertSame('price_level', $preview2['source']);
        $this->assertEquals(80, $preview2['unit_price']);

        // Customer price list overrides the tier.
        $this->postJson('/api/v1/wholesale/customer-price-lists', [
            'customer_id' => $customer->id, 'product_id' => $product->id, 'unit_price' => 65,
        ])->assertStatus(201);

        $preview3 = $this->postJson('/api/v1/wholesale/price-preview', [
            'customer_id' => $customer->id, 'product_id' => $product->id, 'quantity' => 10,
        ])->assertOk()->json('data');
        $this->assertSame('customer_price_list', $preview3['source']);
        $this->assertEquals(65, $preview3['unit_price']);

        // Bulk discount applies when no tier/list matches.
        $this->deleteJson("/api/v1/wholesale/price-tiers/{$tier['id']}")->assertOk();
        CustomerPriceList::where('customer_id', $customer->id)->delete();
        $this->postJson('/api/v1/wholesale/bulk-discounts', [
            'name' => 'Volume 20', 'product_id' => $product->id, 'min_quantity' => 20, 'discount_percent' => 10,
        ])->assertStatus(201);

        $preview4 = $this->postJson('/api/v1/wholesale/price-preview', [
            'customer_id' => $customer->id, 'product_id' => $product->id, 'quantity' => 20,
        ])->assertOk()->json('data');
        $this->assertSame('bulk_discount', $preview4['source']);
        $this->assertEquals(72, $preview4['unit_price']); // 80 - 10%

        // Distributor price for a distributor customer.
        $distributor = $this->customer(['is_distributor' => true, 'price_level' => 'dealer']);
        $preview5 = $this->postJson('/api/v1/wholesale/price-preview', [
            'customer_id' => $distributor->id, 'product_id' => $product->id, 'quantity' => 1,
        ])->assertOk()->json('data');
        $this->assertSame('price_level', $preview5['source']);
        $this->assertEquals(60, $preview5['unit_price']);
    }

    public function test_price_validity_period_is_respected_and_billing_uses_the_engine(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $product = $this->product(100, 80);
        $customer = $this->customer();

        // An expired tier must not apply.
        ProductPriceTier::create([
            'product_id' => $product->id, 'price_level' => 'wholesale', 'min_quantity' => 1,
            'unit_price' => 50, 'valid_from' => now()->subDays(30)->toDateString(),
            'valid_to' => now()->subDays(1)->toDateString(), 'is_active' => true, 'business_type' => 'wholesale',
        ]);
        $this->postJson('/api/v1/wholesale/price-preview', [
            'customer_id' => $customer->id, 'product_id' => $product->id, 'quantity' => 2,
        ])->assertOk()->assertJsonPath('data.unit_price', 80);

        // A currently-valid tier applies at POS billing.
        ProductPriceTier::create([
            'product_id' => $product->id, 'price_level' => 'wholesale', 'min_quantity' => 5,
            'unit_price' => 70, 'valid_from' => now()->subDay()->toDateString(),
            'valid_to' => now()->addDays(10)->toDateString(), 'is_active' => true, 'business_type' => 'wholesale',
        ]);

        Sanctum::actingAs($this->cashier());
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
            'payment_method' => 'cash', 'customer_id' => $customer->id,
        ])->assertStatus(201)->json('data');
        $this->assertEquals(350, round((float) $order['subtotal'], 2)); // 5 × 70
    }

    // ---- Credit management -------------------------------------------------

    public function test_credit_limit_hold_due_dates_partial_payment_and_reminders(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $product = $this->product(100, 80);
        $customer = $this->customer([
            'credit_limit' => 500, 'credit_due_days' => 15, 'credit_hold' => false,
        ]);

        Sanctum::actingAs($this->cashier());
        // Credit sale within limit → charged with a due date 15 days out.
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]], // 400
            'payment_method' => 'credit', 'customer_id' => $customer->id,
        ])->assertStatus(201)->json('data');

        $customer->refresh();
        $this->assertEquals(round((float) $order['total'], 2), round((float) $customer->balance, 2));
        $entry = $customer->ledgerEntries()->where('type', 'sale')->latest('id')->first();
        $this->assertNotNull($entry->due_date);
        $this->assertSame(now()->addDays(15)->toDateString(), $entry->due_date->toDateString());

        // Next credit sale would exceed the 500 limit → blocked.
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]], // 160 → 560 > 500
            'payment_method' => 'credit', 'customer_id' => $customer->id,
        ])->assertStatus(422);

        // Admin override succeeds and is audited.
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'credit', 'customer_id' => $customer->id, 'ignore_credit_limit' => true,
        ])->assertStatus(201);

        // Credit hold blocks new credit sales until overridden.
        $customer->update(['credit_hold' => true, 'credit_limit' => 5000]);
        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'credit', 'customer_id' => $customer->id,
        ])->assertStatus(422);

        // Partial payment reduces the balance through the ledger.
        Sanctum::actingAs($admin);
        $before = (float) $customer->fresh()->balance;
        $this->postJson("/api/v1/wholesale/customers/{$customer->id}/payments", ['amount' => 100])
            ->assertStatus(201);
        $this->assertEquals(round($before - 100, 2), round((float) $customer->fresh()->balance, 2));
        $this->assertDatabaseHas('customer_ledger_entries', [
            'customer_id' => $customer->id, 'type' => 'payment', 'amount' => 100,
        ]);

        // Statement + aging + reminder generation.
        $statement = $this->getJson("/api/v1/wholesale/customers/{$customer->id}/statement")
            ->assertOk()->json('data');
        $this->assertArrayHasKey('aging', $statement);
        $this->assertArrayHasKey('credit_due_days', $statement);

        // Age an entry into the past so a reminder is produced.
        $customer->ledgerEntries()->where('type', 'sale')->update(['due_date' => now()->subDays(40)->toDateString()]);
        $reminders = $this->postJson('/api/v1/wholesale/credit/reminders/generate')->assertStatus(201)->json('data');
        $this->assertNotEmpty($reminders);

        $aging = $this->getJson('/api/v1/wholesale/credit/aging')->assertOk()->json('data');
        $this->assertGreaterThan(0, $aging['receivables']['totals']['days_31_60']);
    }

    // ---- Sales order / fulfilment -----------------------------------------

    public function test_sales_order_partial_fulfilment_backorder_dispatch_delivery_and_invoice(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $warehouse = $this->branch('WH1');
        $product = $this->product(100, 80, 0, 5, true); // only 5 in stock
        $product->addToBranchStock($warehouse->id, 5);
        $batch = ProductBatch::create([
            'product_id' => $product->id, 'branch_id' => $warehouse->id, 'batch_number' => 'B-1',
            'expiry_date' => now()->addMonths(6)->toDateString(), 'cost_price' => 50, 'quantity' => 5,
        ]);
        $customer = $this->customer(['credit_limit' => 5000, 'credit_due_days' => 30]);
        $salesman = \App\Models\Salesman::create(['name' => 'Rep', 'phone' => '+1999'.$this->next(), 'commission_percent' => 10, 'business_type' => 'wholesale']);
        $customer->update(['salesman_id' => $salesman->id]);

        // Order 10 units at the tier price.
        ProductPriceTier::create([
            'product_id' => $product->id, 'price_level' => 'wholesale', 'min_quantity' => 10,
            'unit_price' => 70, 'is_active' => true, 'business_type' => 'wholesale',
        ]);
        $order = $this->postJson('/api/v1/wholesale/sales-orders', [
            'customer_id' => $customer->id, 'branch_id' => $warehouse->id,
            'items' => [['product_id' => $product->id, 'quantity' => 10]],
            'confirm' => true,
        ])->assertStatus(201)->json('data');
        $this->assertEquals(700, round((float) $order['total'], 2));
        $this->assertSame('confirmed', $order['status']);

        // Availability shows a shortfall of 5.
        $availability = $this->getJson("/api/v1/wholesale/sales-orders/{$order['id']}/availability")
            ->assertOk()->json('data');
        $this->assertEquals(5, $availability[0]['available']);
        $this->assertEquals(5, $availability[0]['shortfall']);

        // Auto-allocation ships only the available 5; the remaining 5 is a backorder.
        $shipment = $this->postJson("/api/v1/wholesale/sales-orders/{$order['id']}/shipments", [])
            ->assertStatus(201)->json('data');
        $this->assertEquals(5, (float) $shipment['items'][0]['quantity']);

        $backorders = $this->getJson('/api/v1/wholesale/backorders')->assertOk()->json('data');
        $this->assertCount(1, $backorders);
        $this->assertEquals(5, $backorders[0]['backorder']);

        // Picking → packing → dispatch deducts stock + batch.
        $this->patchJson("/api/v1/wholesale/shipments/{$shipment['id']}", ['status' => 'picking'])->assertOk();
        $this->patchJson("/api/v1/wholesale/shipments/{$shipment['id']}", ['status' => 'packed'])->assertOk();
        $this->patchJson("/api/v1/wholesale/shipments/{$shipment['id']}", ['status' => 'dispatched'])->assertOk();

        $this->assertEquals(0, (float) $product->fresh()->stock_quantity);
        $this->assertEquals(0, (float) $batch->fresh()->quantity);

        // Delivery raises a credit invoice and posts to AR.
        $delivered = $this->patchJson("/api/v1/wholesale/shipments/{$shipment['id']}", ['status' => 'delivered'])
            ->assertOk()->json('data');
        $this->assertSame('delivered', $delivered['status']);
        $this->assertNotNull($delivered['pos_order_id']);

        $invoice = PosOrder::find($delivered['pos_order_id']);
        $this->assertEquals(350, round((float) $invoice->total, 2)); // 5 × 70
        $this->assertEquals(350, round((float) $customer->fresh()->balance, 2));
        $this->assertSame('partially_delivered', \App\Models\SalesOrder::find($order['id'])->status);

        // Commission recorded for the salesman (10% of 350).
        $this->assertDatabaseHas('distributor_commissions', [
            'salesman_id' => $salesman->id, 'pos_order_id' => $invoice->id, 'commission_amount' => 35,
        ]);

        // Restock and ship the backorder; the order becomes invoiced.
        $product->adjustStock(5, 'restock', 'Restock', $admin->id, $warehouse->id);
        $shipment2 = $this->postJson("/api/v1/wholesale/sales-orders/{$order['id']}/shipments", [])
            ->assertStatus(201)->json('data');
        $this->assertEquals(5, (float) $shipment2['items'][0]['quantity']);
        $this->patchJson("/api/v1/wholesale/shipments/{$shipment2['id']}", ['status' => 'picking'])->assertOk();
        $this->patchJson("/api/v1/wholesale/shipments/{$shipment2['id']}", ['status' => 'packed'])->assertOk();
        $this->patchJson("/api/v1/wholesale/shipments/{$shipment2['id']}", ['status' => 'dispatched'])->assertOk();
        $this->patchJson("/api/v1/wholesale/shipments/{$shipment2['id']}", ['status' => 'delivered'])->assertOk();

        $this->assertSame('invoiced', \App\Models\SalesOrder::find($order['id'])->status);
        $this->assertEquals(700, round((float) $customer->fresh()->balance, 2));
    }

    // ---- Returns -----------------------------------------------------------

    public function test_sales_return_restocks_and_credits_the_customer(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $product = $this->product(100, 80, 0, 10);
        $customer = $this->customer(['balance' => 200]);
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'credit', 'customer_id' => $customer->id,
        ])->assertStatus(201)->json('data');

        $before = (float) $customer->fresh()->balance; // 360
        $return = $this->postJson('/api/v1/wholesale/sales-returns', [
            'customer_id' => $customer->id,
            'pos_order_id' => $order['id'],
            'refund_method' => 'credit_note',
            'reason' => 'Damaged',
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 80]],
        ])->assertStatus(201)->json('data');

        $this->assertEquals(80, round((float) $return['total'], 2));
        $this->assertEquals(round($before - 80, 2), round((float) $customer->fresh()->balance, 2));
        $this->assertDatabaseHas('customer_ledger_entries', [
            'customer_id' => $customer->id, 'type' => 'adjustment', 'amount' => 80,
        ]);
        // Restocked (stock started at 10, sold 2 → 8, returned 1 → 9).
        $this->assertEquals(9, (float) $product->fresh()->stock_quantity);
    }

    public function test_supplier_return_reduces_stock_and_payable(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $product = $this->product(100, 80, 0, 20);
        $batch = ProductBatch::create([
            'product_id' => $product->id, 'batch_number' => 'S-1', 'expiry_date' => now()->addMonths(3)->toDateString(),
            'cost_price' => 50, 'quantity' => 10,
        ]);
        $supplier = $this->supplier();
        $supplier->addPurchase(1000, 'PUR-1', 'Opening', $admin->id);

        $return = $this->postJson('/api/v1/wholesale/supplier-returns', [
            'supplier_id' => $supplier->id,
            'reason' => 'Expired',
            'items' => [['product_id' => $product->id, 'batch_id' => $batch->id, 'quantity' => 4]],
        ])->assertStatus(201)->json('data');

        $this->assertEquals(200, round((float) $return['total'], 2)); // 4 × 50
        $this->assertEquals(16, (float) $product->fresh()->stock_quantity);
        $this->assertEquals(6, (float) $batch->fresh()->quantity);
        $this->assertEquals(800, round((float) $supplier->fresh()->payable, 2));
        $this->assertInstanceOf(SupplierReturn::class, SupplierReturn::find($return['id']));
    }

    // ---- Multi-warehouse / batches / forecast ------------------------------

    public function test_warehouse_transfers_batch_movement_and_forecast(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $whA = $this->branch('WH-A');
        $whB = $this->branch('WH-B');
        $product = $this->product(100, 80, 0, 40, true);
        $batch = ProductBatch::create([
            'product_id' => $product->id, 'batch_number' => 'LOT-1',
            'expiry_date' => now()->addMonths(6)->toDateString(), 'cost_price' => 50, 'quantity' => 100,
        ]);

        // Warehouse → branch transfer.
        $this->postJson('/api/v1/wholesale/stock-transfers', [
            'product_id' => $product->id, 'to_branch_id' => $whA->id, 'quantity' => 30,
        ])->assertStatus(201);
        $this->assertEquals(30, (float) BranchStock::where('branch_id', $whA->id)->where('product_id', $product->id)->value('quantity'));

        // Branch A → branch B with a batch: batch quantity moves between lots.
        $batchA = ProductBatch::create([
            'product_id' => $product->id, 'branch_id' => $whA->id, 'batch_number' => 'LOT-A',
            'expiry_date' => now()->addMonths(6)->toDateString(), 'cost_price' => 50, 'quantity' => 20,
        ]);
        $this->postJson('/api/v1/wholesale/stock-transfers', [
            'product_id' => $product->id, 'from_branch_id' => $whA->id, 'to_branch_id' => $whB->id,
            'quantity' => 5, 'batch_id' => $batchA->id,
        ])->assertStatus(201);
        $this->assertEquals(15, (float) $batchA->fresh()->quantity);
        $this->assertDatabaseHas('product_batches', [
            'product_id' => $product->id, 'branch_id' => $whB->id, 'batch_number' => 'LOT-A', 'quantity' => 5,
        ]);
        $this->assertEquals(25, (float) BranchStock::where('branch_id', $whA->id)->where('product_id', $product->id)->value('quantity'));
        $this->assertEquals(5, (float) BranchStock::where('branch_id', $whB->id)->where('product_id', $product->id)->value('quantity'));

        // Warehouse overview + valuation + expiry summary.
        $warehouses = $this->getJson('/api/v1/wholesale/warehouses')->assertOk()->json('data');
        $this->assertNotEmpty($warehouses['warehouses']);
        $this->getJson('/api/v1/wholesale/batches')->assertOk();
        $this->getJson('/api/v1/wholesale/batches/expiry-summary')->assertOk();

        // Forecast: sell some units, then a suggestion appears.
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 30]],
            'payment_method' => 'cash',
        ])->assertStatus(201);
        $forecast = $this->getJson('/api/v1/wholesale/purchase-forecast?days=30&lead_days=7&safety_days=7')
            ->assertOk()->json('data');
        $this->assertNotEmpty($forecast['rows']);
        $this->assertGreaterThan(0, $forecast['rows'][0]['suggested_quantity']);
    }

    // ---- Network / distributors / commissions ------------------------------

    public function test_territory_distributor_vehicle_route_plan_and_commission_flow(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $territory = $this->postJson('/api/v1/wholesale/territories', ['name' => 'North', 'code' => 'N-1'])->assertStatus(201)->json('data');
        $vehicle = $this->postJson('/api/v1/wholesale/vehicles', ['name' => 'Truck 1', 'plate_number' => 'ABC-123'])->assertStatus(201)->json('data');
        $route = $this->postJson('/api/v1/wholesale/routes', [
            'name' => 'Route 1', 'territory_id' => $territory['id'], 'day_of_week' => 'monday', 'vehicle_id' => $vehicle['id'],
        ])->assertStatus(201)->json('data');

        $salesman = $this->postJson('/api/v1/wholesale/salesmen', [
            'name' => 'Dist Rep', 'commission_percent' => 5,
        ])->assertStatus(201)->json('data');

        $distributor = $this->postJson('/api/v1/wholesale/distributors', [
            'name' => 'Distributor One', 'phone' => '+1444'.$this->next(), 'territory_id' => $territory['id'],
            'route_id' => $route['id'], 'salesman_id' => $salesman['id'],
            'distributor_commission_percent' => 8, 'credit_limit' => 2000,
        ])->assertStatus(201)->json('data');
        $this->assertTrue((bool) $distributor['is_distributor']);

        $product = $this->product(100, 80, 60);
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]], // distributor price 60 → 300
            'payment_method' => 'cash', 'customer_id' => $distributor['id'],
        ])->assertStatus(201)->json('data');
        $this->assertEquals(300, round((float) $order['subtotal'], 2));

        $commissions = $this->getJson('/api/v1/wholesale/commissions')->assertOk()->json('data.rows');
        $this->assertCount(1, $commissions);
        $this->assertEquals(24, round((float) $commissions[0]['commission_amount'], 2)); // 8% of 300

        $this->patchJson("/api/v1/wholesale/commissions/{$commissions[0]['id']}/status", ['status' => 'paid'])->assertOk();

        $plans = $this->getJson('/api/v1/wholesale/route-plans?day=monday')->assertOk()->json('data');
        $this->assertSame('Route 1', $plans[0]['name']);
        $this->assertEquals(1, $plans[0]['stops_count']);
    }

    // ---- Portal ------------------------------------------------------------

    public function test_b2b_portal_token_catalog_statement_and_order_placement(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $product = $this->product(100, 80, 0, 50);
        $customer = $this->customer(['price_level' => 'wholesale', 'credit_limit' => 1000]);

        $issued = $this->postJson("/api/v1/wholesale/customers/{$customer->id}/portal-token")
            ->assertOk()->json('data');
        $token = $issued['portal_token'];
        $this->assertNotEmpty($token);

        // Public (no auth) portal endpoints.
        auth()->forgetGuards();
        $catalog = $this->getJson("/api/v1/wholesale/portal/{$token}/catalog")->assertOk()->json('data');
        $this->assertEquals(80, $catalog['products'][0]['price']);

        $this->getJson("/api/v1/wholesale/portal/{$token}/statement")->assertOk();

        $order = $this->postJson("/api/v1/wholesale/portal/{$token}/orders", [
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
        ])->assertStatus(201)->json('data');
        $this->assertEquals(240, round((float) $order['total'], 2));
        $this->assertSame($customer->id, $order['customer_id']);
    }

    // ---- Reports -----------------------------------------------------------

    public function test_all_wholesale_reports_return_data(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $product = $this->product(100, 80, 0, 50);
        $customer = $this->customer(['credit_limit' => 1000]);
        $supplier = $this->supplier();
        $supplier->addPurchase(500, 'PUR-X', 'Stock', $admin->id);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'credit', 'customer_id' => $customer->id,
        ])->assertStatus(201);

        foreach ([
            '/api/v1/wholesale/reports/sales',
            '/api/v1/wholesale/reports/distributor-sales',
            '/api/v1/wholesale/reports/customer-outstanding',
            '/api/v1/wholesale/reports/supplier-outstanding',
            '/api/v1/wholesale/reports/warehouse-valuation',
            '/api/v1/wholesale/reports/stock-movement',
            '/api/v1/wholesale/reports/sales-rep-performance',
            '/api/v1/wholesale/reports/delivery-performance',
            '/api/v1/wholesale/reports/credit-aging',
            '/api/v1/wholesale/reports/product-profitability',
            '/api/v1/wholesale/reports/commissions',
            '/api/v1/wholesale/reports/expiry',
        ] as $url) {
            $this->getJson($url)->assertOk();
        }

        $sales = $this->getJson('/api/v1/wholesale/reports/sales')->assertOk()->json('data');
        $this->assertEquals(1, $sales['summary']['orders_count']);
        $this->assertGreaterThan(0, $sales['summary']['revenue']);

        $profit = $this->getJson('/api/v1/wholesale/reports/product-profitability')->assertOk()->json('data');
        $this->assertGreaterThan(0, $profit['totals']['gross_profit']);
    }
}
