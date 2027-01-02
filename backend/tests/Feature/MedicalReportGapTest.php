<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Medical reporting gaps closed:
 *  - saltWise(): inventory + sales grouped by active ingredient (generic_name)
 *  - tieredExpiry(): expiring stock split into expired / critical / warning / upcoming
 */
class MedicalReportGapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'medical');
        Setting::flushMemo();
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-medgap@example.com', 'phone' => '+10000005051',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
            'business_type' => 'medical',
        ]);
    }

    private function product(array $attrs = []): Product
    {
        return Product::create(array_merge([
            'category_id' => Category::create([
                'name' => 'Med-'.substr(md5(uniqid('', true)), 0, 6),
                'slug' => 'med-'.substr(md5(uniqid('', true)), 0, 16),
                'business_type' => 'medical',
            ])->id,
            'name' => 'Med '.substr(md5(uniqid('', true)), 0, 6),
            'sku' => 'MED-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 100,
            'purchase_price' => 60,
            'stock_quantity' => 0,
            'low_stock_threshold' => 1,
            'is_active' => true,
            'business_type' => 'medical',
        ], $attrs));
    }

    private function batch(Product $product, array $attrs = []): ProductBatch
    {
        return ProductBatch::create(array_merge([
            'product_id' => $product->id,
            'batch_number' => 'LOT-'.substr(md5(uniqid('', true)), 0, 6),
            'expiry_date' => now()->addYear()->toDateString(),
            'quantity' => 10,
        ], $attrs));
    }

    private function sale(Product $product, float $qty, User $user): PosOrder
    {
        $order = PosOrder::create([
            'order_number' => 'POS-'.substr(md5(uniqid('', true)), 0, 16),
            'user_id' => $user->id, 'customer_id' => null,
            'subtotal' => $qty * 100, 'tax' => 0, 'discount_amount' => 0,
            'total' => $qty * 100, 'paid_amount' => $qty * 100, 'credit_amount' => 0,
            'payment_method' => 'cash', 'currency' => 'PKR', 'status' => 'paid',
            'business_type' => 'medical',
        ]);
        PosOrderItem::create([
            'pos_order_id' => $order->id, 'product_id' => $product->id,
            'product_name' => $product->name, 'unit_price' => 100,
            'quantity' => $qty, 'line_total' => $qty * 100,
        ]);

        return $order;
    }

    public function test_salt_wise_groups_inventory_and_sales_by_salt(): void
    {
        $user = $this->admin();
        Sanctum::actingAs($user);
        $para = $this->product(['generic_name' => 'Paracetamol', 'dosage_strength' => '500mg']);
        $ibu = $this->product(['generic_name' => 'Ibuprofen']);
        $uncat = $this->product([]); // no generic_name → Uncategorised

        $this->batch($para, ['quantity' => 50, 'cost_price' => 60]);
        $this->batch($uncat, ['quantity' => 10, 'cost_price' => 30]);
        $this->sale($para, 5, $user);
        $this->sale($ibu, 3, $user);

        $res = $this->getJson('/api/v1/pharmacy/reports/salt-wise')->assertOk();
        $rows = collect($res->json('data.rows'))->keyBy('salt');

        $this->assertCount(3, $res->json('data.rows'));
        // Paracetamol: 50 units × 60 = 3000 stock value; 5 units sold = 500 revenue.
        $this->assertEquals(50, $rows['Paracetamol']['quantity']);
        $this->assertEquals(3000, $rows['Paracetamol']['stock_value']);
        $this->assertEquals(5, $rows['Paracetamol']['units_sold']);
        $this->assertEquals(500, $rows['Paracetamol']['sales_revenue']);
        // Ibuprofen: sales-only (no current stock) still appears.
        $this->assertEquals(0, $rows['Ibuprofen']['quantity']);
        $this->assertEquals(3, $rows['Ibuprofen']['units_sold']);
        $this->assertEquals(300, $rows['Ibuprofen']['sales_revenue']);
        // Uncategorised product grouped under the fallback salt.
        $this->assertEquals(10, $rows['Uncategorised']['quantity']);
        $this->assertEquals(0, $rows['Uncategorised']['units_sold']);

        $this->assertEquals(3300, $res->json('data.totals.stock_value'));
        $this->assertEquals(800, $res->json('data.totals.sales_revenue'));
    }

    public function test_tiered_expiry_splits_into_bands(): void
    {
        Sanctum::actingAs($this->admin());
        $expired = $this->batch($this->product(), ['quantity' => 10, 'cost_price' => 60, 'expiry_date' => now()->subDay()->toDateString()]);
        $critical = $this->batch($this->product(), ['quantity' => 20, 'cost_price' => 50, 'expiry_date' => now()->addDays(3)->toDateString()]);
        $warning = $this->batch($this->product(), ['quantity' => 30, 'cost_price' => 40, 'expiry_date' => now()->addDays(20)->toDateString()]);
        $upcoming = $this->batch($this->product(), ['quantity' => 40, 'cost_price' => 30, 'expiry_date' => now()->addDays(45)->toDateString()]);

        $res = $this->getJson('/api/v1/pharmacy/reports/tiered-expiry')->assertOk();
        $tiers = $res->json('data.tiers');

        $this->assertEquals(1, count($tiers['expired']['batches']));
        $this->assertEquals(10, $tiers['expired']['units']);
        $this->assertEquals(600, $tiers['expired']['value']);
        $this->assertEquals(1, count($tiers['critical']['batches']));
        $this->assertEquals(20, $tiers['critical']['units']);
        $this->assertEquals(1, count($tiers['warning']['batches']));
        $this->assertEquals(30, $tiers['warning']['units']);
        $this->assertEquals(1, count($tiers['upcoming']['batches']));
        $this->assertEquals(40, $tiers['upcoming']['units']);

        $this->assertEquals(100, $res->json('data.totals.units'));
        $this->assertEquals(4000, $res->json('data.totals.value'));
    }

    public function test_tiered_expiry_excludes_other_business_types(): void
    {
        Sanctum::actingAs($this->admin());
        // Grocery vertical batch must not leak into the medical report.
        $this->batch(
            $this->product(['business_type' => 'grocery']),
            ['quantity' => 999, 'expiry_date' => now()->subDay()->toDateString()]
        );

        $res = $this->getJson('/api/v1/pharmacy/reports/tiered-expiry')->assertOk();
        $this->assertEquals(0, count($res->json('data.tiers.expired.batches')));
        $this->assertEquals(0, $res->json('data.totals.units'));
    }

    public function test_drap_report_summary(): void
    {
        $user = $this->admin();
        Sanctum::actingAs($user);
        $normal = $this->product(['generic_name' => 'Paracetamol']);
        $controlled = $this->product(['generic_name' => 'Morphine', 'is_controlled' => true]);
        $this->batch($normal, ['quantity' => 50, 'cost_price' => 60]);
        $this->batch($controlled, ['quantity' => 10, 'cost_price' => 100]);
        $supplier = Supplier::create(['name' => 'MedDist', 'business_type' => 'medical']);
        Purchase::create([
            'supplier_id' => $supplier->id, 'user_id' => $user->id,
            'subtotal' => 5000, 'tax' => 0, 'total' => 5000, 'status' => 'received',
            'purchase_date' => now()->toDateString(),
        ]);

        $res = $this->getJson('/api/v1/pharmacy/reports/drap-report')->assertOk();

        $this->assertEquals('medical', $res->json('data.business_type'));
        $this->assertEquals(2, $res->json('data.inventory.product_count'));
        $this->assertEquals(1, $res->json('data.inventory.controlled_products'));
        $this->assertEquals(10, $res->json('data.inventory.controlled_units'));
        // 50 × 60 + 10 × 100 = 3000 + 1000 = 4000.
        $this->assertEquals(4000, $res->json('data.inventory.stock_value'));
        $this->assertEquals(2, count($res->json('data.by_category')));
        $this->assertEquals(1, $res->json('data.purchases.count'));
        $this->assertEquals(5000, $res->json('data.purchases.value'));
        $this->assertEquals(1, $res->json('data.suppliers_registered'));
    }

    public function test_pharmacy_purchase_reports_do_not_query_a_missing_purchases_business_type_column(): void
    {
        // Regression: both reports filtered on `pu.business_type`, a column the
        // purchases table does not have → 500. Purchases are scoped via their
        // products / supplier instead.
        $user = $this->admin();
        Sanctum::actingAs($user);
        $supplier = Supplier::create(['name' => 'MedDist', 'business_type' => 'medical']);
        $product = $this->product(['generic_name' => 'Paracetamol']);
        $purchase = Purchase::create([
            'supplier_id' => $supplier->id, 'user_id' => $user->id,
            'subtotal' => 1000, 'tax' => 0, 'total' => 1000, 'status' => 'received',
            'purchase_date' => now()->toDateString(),
        ]);
        PurchaseItem::create([
            'purchase_id' => $purchase->id, 'product_id' => $product->id,
            'product_name' => $product->name, 'quantity' => 10, 'received_quantity' => 10,
            'unit_cost' => 100, 'line_total' => 1000,
        ]);

        $analysis = $this->getJson('/api/v1/pharmacy/reports/purchase-analysis')->assertOk();
        $this->assertCount(1, $analysis->json('data.rows'));
        $this->assertEquals(1000, $analysis->json('data.rows.0.value'));

        $perf = $this->getJson('/api/v1/pharmacy/reports/supplier-performance')->assertOk();
        $row = collect($perf->json('data.rows'))->firstWhere('supplier', 'MedDist');
        $this->assertNotNull($row);
        $this->assertEquals(1, $row['orders']);
    }
}
