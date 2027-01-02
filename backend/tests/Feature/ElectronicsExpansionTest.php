<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\DeviceModel;
use App\Models\Product;
use App\Models\ProductSerial;
use App\Models\Purchase;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Electronics vertical expansion: device catalogue (models/specs/bundles),
 * dual-IMEI validation, lifecycle history, repair workflow, trade-in/buyback,
 * RMA, financing, customer device history and the expanded reports.
 */
class ElectronicsExpansionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Electronics Admin', 'email' => 'el-exp-admin@local.test', 'phone' => '+1000007101',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Electronics Cashier', 'email' => 'el-exp-cashier@local.test', 'phone' => '+1000007102',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'electronics');
    }

    private function product(array $overrides = []): Product
    {
        $cat = Category::create([
            'name' => 'EL-'.substr(md5(uniqid('', true)), 0, 16),
            'slug' => 'el-'.substr(md5(uniqid('', true)), 0, 16),
            'business_type' => 'electronics',
        ]);

        return Product::create(array_merge([
            'category_id' => $cat->id, 'business_type' => 'electronics',
            'name' => 'Phone-'.substr(md5(uniqid('', true)), 0, 16),
            'sku' => 'PH-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 60000, 'purchase_price' => 50000,
            'stock_quantity' => 10,
        ], $overrides));
    }

    /**
     * Build a valid 15-digit IMEI from a 14-digit prefix (Luhn check digit).
     */
    private function imei(string $prefix14): string
    {
        $sum = 0;
        for ($i = 0; $i < 14; $i++) {
            $d = (int) $prefix14[$i];
            if ($i % 2 === 1) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
        }

        return $prefix14.((10 - ($sum % 10)) % 10);
    }

    public function test_device_model_specs_and_bundle_crud(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product();

        $brand = $this->postJson('/api/v1/brands', ['name' => 'Samsung-'.substr(md5(uniqid('', true)), 0, 6)])->assertStatus(201)->json('data');

        $model = $this->postJson('/api/v1/electronics/device-models', [
            'brand_id' => $brand['id'],
            'name' => 'Galaxy S24',
            'model_number' => 'SM-S921',
            'category' => 'mobile',
            'specs' => ['ram' => '8GB', 'storage' => '256GB', 'screen' => '6.2"'],
            'release_year' => 2024,
        ])->assertStatus(201)->json('data');

        $this->assertEquals('8GB', $model['specs']['ram']);
        $this->assertSame('Galaxy S24', $this->getJson('/api/v1/electronics/device-models?search=Galaxy')->assertOk()->json('data')[0]['name']);

        // Bundle with items.
        $bundle = $this->postJson('/api/v1/electronics/bundles', [
            'name' => 'Starter Kit',
            'sku' => 'KIT-1',
            'price' => 65000,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertStatus(201)->json('data');
        $this->assertCount(1, $bundle['items']);

        $this->putJson("/api/v1/electronics/bundles/{$bundle['id']}", [
            'name' => 'Starter Kit Plus', 'price' => 70000,
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertOk();
        $this->assertCount(1, $this->getJson('/api/v1/electronics/bundles')->assertOk()->json('data'));

        // Device model update + delete guard (none has serials yet → delete ok).
        $this->putJson("/api/v1/electronics/device-models/{$model['id']}", [
            'brand_id' => $brand['id'], 'name' => 'Galaxy S24', 'category' => 'mobile',
            'specs' => ['ram' => '12GB'],
        ])->assertOk();
        $this->deleteJson("/api/v1/electronics/device-models/{$model['id']}")->assertOk();
    }

    public function test_dual_imei_validation_and_duplicate_block(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product();
        $imei1 = $this->imei('35693803564380');
        $imei2 = $this->imei('35693803564391');

        // Invalid IMEI (bad check digit) is rejected.
        $this->postJson('/api/v1/electronics/serials', [
            'product_id' => $product->id, 'serial_number' => 'SN-BAD', 'imei1' => '356938035643800',
        ])->assertStatus(422)->assertJsonValidationErrors('imei1');

        $serial = $this->postJson('/api/v1/electronics/serials', [
            'product_id' => $product->id, 'serial_number' => 'SN-DUAL-1',
            'imei1' => $imei1, 'imei2' => $imei2,
            'condition' => 'new', 'cost_price' => 48000,
        ])->assertStatus(201)->json('data');
        $this->assertSame($imei1, $serial['imei1']);
        $this->assertSame($imei2, $serial['imei2']);

        // Duplicate IMEI in either slot is blocked.
        $this->postJson('/api/v1/electronics/serials', [
            'product_id' => $product->id, 'serial_number' => 'SN-DUAL-2', 'imei1' => $imei1,
        ])->assertStatus(422)->assertJsonValidationErrors('imei1');
        $this->postJson('/api/v1/electronics/serials', [
            'product_id' => $product->id, 'serial_number' => 'SN-DUAL-3', 'imei2' => $imei2,
        ])->assertStatus(422)->assertJsonValidationErrors('imei2');

        // Lookup by IMEI finds the device.
        $lookup = $this->getJson('/api/v1/electronics/device/lookup?query='.$imei2)->assertOk()->json('data');
        $this->assertSame('SN-DUAL-1', $lookup['serial']['serial_number']);
    }

    public function test_device_lifecycle_activation_and_lookup(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product();
        $serial = $this->postJson('/api/v1/electronics/serials', [
            'product_id' => $product->id, 'serial_number' => 'SN-LIFE-1',
        ])->assertStatus(201)->json('data');

        $this->postJson("/api/v1/electronics/serials/{$serial['id']}/activate", ['activation_code' => 'ACT-1'])
            ->assertOk();
        // Second activation is blocked.
        $this->postJson("/api/v1/electronics/serials/{$serial['id']}/activate")->assertStatus(409);

        $this->putJson("/api/v1/electronics/serials/{$serial['id']}/condition", [
            'condition' => 'refurbished', 'grade' => 'A',
        ])->assertOk();

        $events = $this->getJson("/api/v1/electronics/serials/{$serial['id']}/events")->assertOk()->json('data');
        $this->assertSame('refurbished', $events['serial']['condition']);
        $eventNames = collect($events['events'])->pluck('event')->all();
        $this->assertContains('registered', $eventNames);
        $this->assertContains('activation', $eventNames);
        $this->assertContains('condition_changed', $eventNames);
    }

    public function test_repair_workflow_inspection_approval_parts_and_delivery(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product();
        $part = $this->product(['name' => 'Charging Port Part', 'stock_quantity' => 5, 'purchase_price' => 1000, 'selling_price' => 1500]);
        $serial = $this->postJson('/api/v1/electronics/serials', [
            'product_id' => $product->id, 'serial_number' => 'SN-REP-1',
        ])->assertStatus(201)->json('data');

        $center = $this->postJson('/api/v1/electronics/service-centers', [
            'name' => 'City Service Center', 'phone' => '+1000007200',
        ])->assertStatus(201)->json('data');
        $tech = $this->postJson('/api/v1/electronics/technicians', [
            'name' => 'Ali Tech', 'specialization' => 'Motherboard', 'service_center_id' => $center['id'],
        ])->assertStatus(201)->json('data');

        $job = $this->postJson('/api/v1/electronics/repairs', [
            'customer_name' => 'Sara', 'customer_phone' => '+1000008888',
            'product_id' => $product->id, 'serial_id' => $serial['id'],
            'device_brand' => 'Samsung', 'device_model' => 'A54',
            'issue_description' => 'No charging',
        ])->assertStatus(201)->json('data');
        $this->assertSame('pending', $job['approval_status']);
        $this->assertNotNull($job['received_at']);

        $this->postJson("/api/v1/electronics/repairs/{$job['id']}/inspect", [
            'inspection_notes' => 'Port damaged', 'estimated_cost' => 2500,
        ])->assertOk()->assertJsonPath('data.status', 'diagnosed');

        $this->postJson("/api/v1/electronics/repairs/{$job['id']}/estimate", [
            'estimated_cost' => 2500, 'labour_charges' => 800,
        ])->assertOk()->assertJsonPath('data.estimated_cost', 2500);

        $this->postJson("/api/v1/electronics/repairs/{$job['id']}/approval", [
            'approval_status' => 'approved',
        ])->assertOk()->assertJsonPath('data.approval_status', 'approved');

        $this->postJson("/api/v1/electronics/repairs/{$job['id']}/assign", [
            'technician_id' => $tech['id'],
        ])->assertOk()->assertJsonPath('data.technician', 'Ali Tech');

        // Adding a product-linked part consumes its stock.
        $this->postJson("/api/v1/electronics/repairs/{$job['id']}/parts", [
            'part_name' => 'Charging Port', 'quantity' => 1, 'unit_price' => 1200, 'product_id' => $part->id,
        ])->assertStatus(201);
        $this->assertSame(4.0, (float) $part->refresh()->stock_quantity);

        // Delivery stamps the repair warranty window.
        $this->postJson("/api/v1/electronics/repairs/{$job['id']}/deliver", [
            'repair_warranty_days' => 30,
        ])->assertOk()->assertJsonPath('data.status', 'delivered');

        $detail = $this->getJson("/api/v1/electronics/repairs/{$job['id']}")->assertOk()->json('data');
        $this->assertSame('delivered', $detail['status']);
        $this->assertEquals(2000, round((float) $detail['balance_due'], 2)); // 1200 + 800
        $this->assertNotNull($detail['warranty_end_date']);
        $this->assertNotNull($detail['delivered_at']);

        // Repair part inventory endpoint lists the part.
        $this->getJson('/api/v1/electronics/repair-parts?search=Charging')->assertOk()
            ->assertJsonPath('data.0.name', 'Charging Port Part');
    }

    public function test_trade_in_evaluation_buyback_used_inventory_and_void(): void
    {
        Sanctum::actingAs($this->admin());
        $oldProduct = $this->product(['name' => 'Old Phone', 'selling_price' => 40000, 'purchase_price' => 30000]);
        $newProduct = $this->product(['name' => 'New Phone', 'selling_price' => 80000, 'purchase_price' => 60000]);

        // Evaluation returns a condition-discounted suggestion.
        $eval = $this->postJson('/api/v1/electronics/trade-ins/evaluate', [
            'old_product_id' => $oldProduct->id, 'device_condition' => 'good', 'age_months' => 12,
        ])->assertOk()->json('data');
        $this->assertGreaterThan(0, $eval['suggested_value']);
        $this->assertLessThan(40000, $eval['suggested_value']);

        // Buyback acquires a used device into inventory.
        $buyback = $this->postJson('/api/v1/electronics/trade-ins', [
            'customer_name' => 'Usman', 'customer_phone' => '+1000006666',
            'old_product_id' => $oldProduct->id, 'old_product_name' => 'Old Phone',
            'old_serial_number' => 'SN-OLD-001',
            'device_condition' => 'good', 'valuation_notes' => 'Minor scratches',
            'trade_value' => 20000, 'cost_value' => 18000, 'mode' => 'buyback',
        ])->assertStatus(201)->json('data');

        $this->assertSame('buyback', $buyback['mode']);
        $this->assertNotNull($buyback['used_serial']);
        $usedSerial = ProductSerial::find($buyback['used_serial']['id']);
        $this->assertSame(ProductSerial::IN_STOCK, $usedSerial->status);
        $this->assertSame(ProductSerial::CONDITION_USED, $usedSerial->condition);
        $this->assertSame('buyback', $usedSerial->acquisition_type);
        $this->assertSame(18000.0, (float) $usedSerial->cost_price);

        $used = $this->getJson('/api/v1/electronics/used-devices')->assertOk()->json('data');
        $this->assertCount(1, $used);
        $this->assertSame('SN-OLD-001', $used[0]['serial_number']);

        $this->getJson('/api/v1/electronics/trade-ins/buybacks')->assertOk()->assertJsonCount(1, 'data');
        $summary = $this->getJson('/api/v1/electronics/trade-ins/valuation-summary')->assertOk()->json('data');
        $this->assertEquals(20000, $summary['total_value']);

        // Trade-in against a new device computes the difference.
        $trade = $this->postJson('/api/v1/electronics/trade-ins', [
            'customer_name' => 'Usman', 'old_product_name' => 'Old Phone 2',
            'old_product_id' => $oldProduct->id, 'old_serial_number' => 'SN-OLD-002',
            'trade_value' => 25000, 'new_product_id' => $newProduct->id, 'mode' => 'trade_in',
        ])->assertStatus(201)->json('data');
        $this->assertEquals(55000, (float) $trade['price_difference']); // 80000 - 25000

        // Voiding the trade-in returns the acquired unit to the customer.
        $this->patchJson("/api/v1/electronics/trade-ins/{$trade['id']}/void")->assertOk();
        $used2 = ProductSerial::where('serial_number', 'SN-OLD-002')->first();
        $this->assertSame(ProductSerial::RETURNED, $used2->status);
    }

    public function test_rma_lifecycle_restores_device(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product();
        $serial = $this->postJson('/api/v1/electronics/serials', [
            'product_id' => $product->id, 'serial_number' => 'SN-RMA-1',
        ])->assertStatus(201)->json('data');

        $rma = $this->postJson('/api/v1/electronics/rma', [
            'serial_id' => $serial['id'], 'customer_name' => 'Kamran',
            'reason' => 'Dead on arrival', 'claim_type' => 'replacement',
        ])->assertStatus(201)->json('data');

        $this->assertSame(ProductSerial::IN_RMA, ProductSerial::find($serial['id'])->status);
        $this->assertSame('pending', $rma['status']);

        $this->patchJson("/api/v1/electronics/rma/{$rma['id']}/status", [
            'status' => 'sent', 'supplier_rma_number' => 'SUP-RMA-99',
        ])->assertOk()->assertJsonPath('data.status', 'sent');

        $this->patchJson("/api/v1/electronics/rma/{$rma['id']}/status", [
            'status' => 'replacement_received', 'resolution_notes' => 'New unit received',
        ])->assertOk();

        $this->assertSame(ProductSerial::IN_STOCK, ProductSerial::find($serial['id'])->status);
        $this->getJson('/api/v1/electronics/rma')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_financing_approval_and_provider_portfolio(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product();

        $plan = $this->postJson('/api/v1/electronics/installments', [
            'customer_name' => 'Hamza', 'customer_phone' => '+1000009999',
            'product_id' => $product->id,
            'total_amount' => 60000, 'down_payment' => 20000, 'months' => 4,
            'interest_percent' => 5, 'processing_fee' => 500,
            'finance_provider' => 'Bank Alfalah', 'finance_reference' => 'BA-123',
            'start_date' => now()->toDateString(),
        ])->assertStatus(201)->json('data');

        $this->assertEquals(500, (float) $plan['processing_fee']);
        $this->assertSame('Bank Alfalah', $plan['finance_provider']);

        $this->postJson("/api/v1/electronics/installments/{$plan['id']}/approve", [
            'finance_provider' => 'Bank Alfalah', 'processing_fee' => 750,
        ])->assertOk();

        $providers = $this->getJson('/api/v1/electronics/finance/providers')->assertOk()->json('data');
        $this->assertSame(1, $providers['totals']['plans']);
        $this->assertSame('Bank Alfalah', $providers['providers'][0]['provider']);
        $this->assertEquals(750, $providers['providers'][0]['processing_fees']);
    }

    public function test_sale_assigns_customer_and_records_lifecycle(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $product = $this->product(['stock_quantity' => 0]);
        $customer = Customer::create([
            'name' => 'Buyer', 'phone' => '+1000007300', 'business_type' => 'electronics',
        ]);

        $serial = $this->postJson('/api/v1/electronics/serials', [
            'product_id' => $product->id, 'serial_number' => 'SN-SALE-1',
        ])->assertStatus(201)->json('data');
        $product->adjustStock(1, 'restock', 'seed', $admin->id, null);

        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'serial_numbers' => ['SN-SALE-1']]],
            'customer_id' => $customer->id,
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $sold = ProductSerial::find($serial['id']);
        $this->assertSame(ProductSerial::SOLD, $sold->status);
        $this->assertSame($customer->id, $sold->customer_id);

        $events = $this->getJson("/api/v1/electronics/serials/{$serial['id']}/events")->assertOk()->json('data');
        $this->assertContains('sold', collect($events['events'])->pluck('event')->all());

        // Customer device history surfaces the sold unit.
        Sanctum::actingAs($admin);
        $history = $this->getJson("/api/v1/electronics/customers/{$customer->id}/devices")->assertOk()->json('data');
        $this->assertCount(1, $history['devices']);
        $this->assertSame('SN-SALE-1', $history['devices'][0]['serial_number']);

        $byPhone = $this->getJson('/api/v1/electronics/customers/devices-by-phone?phone='.urlencode('+1000007300'))
            ->assertOk()->json('data');
        $this->assertCount(1, $byPhone['devices']);
    }

    public function test_supplier_warranty_and_reports(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product();
        $serial = $this->postJson('/api/v1/electronics/serials', [
            'product_id' => $product->id, 'serial_number' => 'SN-SUP-1',
        ])->assertStatus(201)->json('data');

        $this->putJson("/api/v1/electronics/serials/{$serial['id']}/supplier-warranty", [
            'supplier_warranty_months' => 12,
            'supplier_warranty_end' => now()->addDays(10)->toDateString(),
        ])->assertOk();

        $report = $this->getJson('/api/v1/electronics/reports/supplier-warranty?days=30')->assertOk()->json('data');
        $this->assertSame(1, $report['count']);

        // All expanded report endpoints answer 200 with a data envelope.
        $endpoints = [
            'device-sales', 'imei-history', 'warranty-claims', 'repair-revenue',
            'repair-performance', 'technician-performance', 'used-devices',
            'trade-in-profitability', 'product-margins', 'rma',
        ];
        foreach ($endpoints as $endpoint) {
            $this->getJson('/api/v1/electronics/reports/'.$endpoint)->assertOk()->assertJsonStructure(['success', 'data']);
        }

        // IMEI history contains the registration event.
        $history = $this->getJson('/api/v1/electronics/reports/imei-history?search=SN-SUP-1')->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(1, $history['count']);
    }

    public function test_purchase_receives_serials_with_imei_and_increments_stock(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $product = $this->product(['stock_quantity' => 0]);
        $supplier = Supplier::create(['name' => 'Dist-'.substr(md5(uniqid('', true)), 0, 8), 'business_type' => 'electronics']);
        $purchase = Purchase::create([
            'supplier_id' => $supplier->id, 'user_id' => $admin->id,
            'reference' => 'PO-'.substr(md5(uniqid('', true)), 0, 8),
            'total' => 100000, 'status' => 'received', 'purchase_date' => now()->toDateString(),
        ]);
        $imei = $this->imei('35693803564380');

        $result = $this->postJson("/api/v1/electronics/purchases/{$purchase->id}/serials", [
            'items' => [
                ['product_id' => $product->id, 'serial_number' => 'SN-PO-1', 'imei1' => $imei, 'cost_price' => 45000, 'supplier_warranty_months' => 12],
                ['product_id' => $product->id, 'serial_number' => 'SN-PO-1'],
            ],
        ])->assertStatus(201)->json('data');

        $this->assertSame(1, $result['created']);
        $this->assertCount(1, $result['errors']);

        $serial = ProductSerial::where('serial_number', 'SN-PO-1')->first();
        $this->assertSame($purchase->id, $serial->purchase_id);
        $this->assertSame($supplier->id, $serial->supplier_id);
        $this->assertSame($imei, $serial->imei1);
        $this->assertNotNull($serial->supplier_warranty_end);
        $this->assertSame(1.0, (float) $product->refresh()->stock_quantity);

        $events = $this->getJson("/api/v1/electronics/serials/{$serial->id}/events")->assertOk()->json('data');
        $names = collect($events['events'])->pluck('event')->all();
        $this->assertContains('purchased', $names);
        $this->assertContains('registered', $names);
    }

    public function test_cashier_cannot_manage_catalogue_or_claims(): void
    {
        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/electronics/device-models', ['name' => 'X'])->assertStatus(403);
        $this->postJson('/api/v1/electronics/service-centers', ['name' => 'X'])->assertStatus(403);
        $this->postJson('/api/v1/electronics/rma', ['reason' => 'X'])->assertStatus(403);

        // Reads remain available to the cashier.
        $this->getJson('/api/v1/electronics/device-models')->assertOk();
        $this->getJson('/api/v1/electronics/warranty-claims')->assertOk();
        $this->getJson('/api/v1/electronics/rma')->assertOk();
    }
}
