<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\StockAdjustment;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Stock movement report (GET /api/v1/inventory/movements).
 *
 * The report is a pure aggregation of movement data the app already writes
 * (sales, purchases, adjustments, transfers) — it introduces no new tables, so
 * these tests create the underlying records directly and assert the report
 * surfaces each source with the correct type and sign.
 */
class InventoryMovementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-mv@test.local', 'phone' => '+1000000001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier', 'email' => 'cashier-mv@test.local', 'phone' => '+1000000002',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function product(string $sku = 'MV-1', ?string $businessType = null): Product
    {
        return Product::create([
            'category_id' => Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'Item '.$sku, 'sku' => $sku,
            'selling_price' => 100, 'purchase_price' => 50, 'stock_quantity' => 100,
            'low_stock_threshold' => 1, 'is_active' => true, 'business_type' => $businessType,
        ]);
    }

    private function branch(string $name): Branch
    {
        return Branch::create(['name' => $name, 'address' => 'Addr', 'phone' => '+1000000000']);
    }

    private function sale(User $user, Product $product, int $qty): void
    {
        $order = PosOrder::create([
            'order_number' => 'POS-MV'.substr(md5(uniqid('', true)), 0, 16), 'user_id' => $user->id,
            'subtotal' => $qty * 100, 'tax' => 0, 'total' => $qty * 100,
            'paid_amount' => $qty * 100, 'credit_amount' => 0, 'payment_method' => 'cash',
            'currency' => 'PKR', 'status' => 'paid',
        ]);
        PosOrderItem::create([
            'pos_order_id' => $order->id, 'product_id' => $product->id,
            'product_name' => $product->name, 'unit_price' => 100, 'quantity' => $qty, 'line_total' => $qty * 100,
        ]);
    }

    private function purchase(User $user, Product $product, int $qty): void
    {
        $supplier = Supplier::create(['name' => 'Supplier', 'phone' => '+1000000999']);
        $purchase = Purchase::create([
            'supplier_id' => $supplier->id, 'user_id' => $user->id, 'reference' => 'PUR-MV'.substr(md5(uniqid('', true)), 0, 16),
            'subtotal' => $qty * 50, 'tax' => 0, 'total' => $qty * 50,
            'paid_amount' => 0, 'credit_amount' => $qty * 50, 'status' => 'received',
            'purchase_date' => now()->toDateString(),
        ]);
        PurchaseItem::create([
            'purchase_id' => $purchase->id, 'product_id' => $product->id,
            'product_name' => $product->name, 'quantity' => $qty, 'received_quantity' => $qty,
            'unit_cost' => 50, 'line_total' => $qty * 50,
        ]);
    }

    private function adjustment(User $user, Product $product, int $delta): void
    {
        StockAdjustment::create([
            'product_id' => $product->id, 'user_id' => $user->id, 'type' => 'adjustment',
            'quantity_change' => $delta, 'stock_before' => 50, 'stock_after' => 50 + $delta,
            'reason' => 'Stocktake correction',
        ]);
    }

    public function test_movement_report_aggregates_all_sources(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $product = $this->product();
        $branchA = $this->branch('Main');
        $branchB = $this->branch('Warehouse');

        $this->sale($admin, $product, 4);          // -4 sale
        $this->purchase($admin, $product, 10);     // +10 purchase
        $this->adjustment($admin, $product, -2);   // -2 adjustment
        StockTransfer::create([
            'product_id' => $product->id, 'from_branch_id' => $branchA->id, 'to_branch_id' => $branchB->id,
            'quantity' => 3, 'user_id' => $admin->id,
        ]); // -3 out (A), +3 in (B)

        $items = $this->getJson('/api/v1/inventory/movements')->json('data.items');
        $types = collect($items)->pluck('type');

        $this->assertTrue($types->contains('sale'), 'sale movement missing');
        $this->assertTrue($types->contains('purchase'), 'purchase movement missing');
        $this->assertTrue($types->contains('adjustment'), 'adjustment movement missing');
        $this->assertTrue($types->contains('transfer_in'), 'transfer_in movement missing');
        $this->assertTrue($types->contains('transfer_out'), 'transfer_out movement missing');

        $sale = collect($items)->firstWhere('type', 'sale');
        $this->assertEquals(-4, $sale['quantity_change']);
        $purchase = collect($items)->firstWhere('type', 'purchase');
        $this->assertEquals(10, $purchase['quantity_change']);
        $adj = collect($items)->firstWhere('type', 'adjustment');
        $this->assertEquals(-2, $adj['quantity_change']);
        $this->assertEquals('Stocktake correction', $adj['reason']);

        $transferIn = collect($items)->firstWhere('type', 'transfer_in');
        $this->assertEquals(3, $transferIn['quantity_change']);
        $this->assertEquals($branchB->id, $transferIn['branch_id']);
        $transferOut = collect($items)->firstWhere('type', 'transfer_out');
        $this->assertEquals(-3, $transferOut['quantity_change']);
        $this->assertEquals($branchA->id, $transferOut['branch_id']);

        // Summary: in = 10 + 3, out = 4 + 2 + 3.
        $summary = $this->getJson('/api/v1/inventory/movements')->json('data.summary');
        $this->assertEquals(13, $summary['in']);
        $this->assertEquals(9, $summary['out']);
    }

    public function test_movement_report_filters_by_product_and_type(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $p1 = $this->product('MV-A');
        $p2 = $this->product('MV-B');

        $this->sale($admin, $p1, 2);
        $this->sale($admin, $p2, 3);
        $this->purchase($admin, $p1, 5);

        $onlyP1 = $this->getJson('/api/v1/inventory/movements?product_id='.$p1->id)->json('data.items');
        $this->assertCount(2, $onlyP1);
        foreach ($onlyP1 as $m) {
            $this->assertEquals($p1->id, $m['product_id']);
        }

        $onlySales = $this->getJson('/api/v1/inventory/movements?types=sale')->json('data.items');
        $this->assertCount(2, $onlySales);
        foreach ($onlySales as $m) {
            $this->assertEquals('sale', $m['type']);
        }
    }

    public function test_movement_report_filters_by_date_range(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $product = $this->product();
        $this->sale($admin, $product, 1);

        $future = $this->getJson('/api/v1/inventory/movements?from='.now()->addDays(5)->toDateString())->json('data.meta.total');
        $this->assertEquals(0, $future);

        $today = $this->getJson('/api/v1/inventory/movements?from='.now()->subDays(1)->toDateString().'&to='.now()->addDays(1)->toDateString())->json('data.meta.total');
        $this->assertGreaterThanOrEqual(1, $today);
    }

    public function test_movement_report_uses_received_quantity_not_ordered_quantity(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $product = $this->product('MV-PARTIAL');
        $supplier = Supplier::create(['name' => 'Supplier', 'phone' => '+1000000998']);
        $purchase = Purchase::create([
            'supplier_id' => $supplier->id, 'user_id' => $admin->id, 'reference' => 'PUR-PARTIAL',
            'subtotal' => 500, 'tax' => 0, 'total' => 500,
            'paid_amount' => 0, 'credit_amount' => 500, 'status' => 'partial',
            'purchase_date' => now()->toDateString(),
        ]);
        PurchaseItem::create([
            'purchase_id' => $purchase->id, 'product_id' => $product->id,
            'product_name' => $product->name, 'quantity' => 10, 'received_quantity' => 4,
            'unit_cost' => 50, 'line_total' => 500,
        ]);

        $items = $this->getJson('/api/v1/inventory/movements')->json('data.items');
        $purchaseMove = collect($items)->firstWhere('type', 'purchase');
        // Only the 4 units actually received moved into stock — never the 10 ordered.
        $this->assertEquals(4, $purchaseMove['quantity_change']);
    }

    public function test_movement_report_respects_business_isolation(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $own = $this->product('MV-OWN');
        $other = $this->product('MV-OTHER', 'medical');

        $this->sale($admin, $own, 1);
        $this->sale($admin, $other, 1);

        $items = $this->getJson('/api/v1/inventory/movements')->json('data.items');
        $products = collect($items)->pluck('sku')->unique();
        $this->assertTrue($products->contains('MV-OWN'));
        $this->assertFalse($products->contains('MV-OTHER'), 'another business product leaked into movements');
    }

    public function test_movement_report_is_admin_only(): void
    {
        $this->getJson('/api/v1/inventory/movements')->assertStatus(401);

        Sanctum::actingAs($this->cashier());
        $this->getJson('/api/v1/inventory/movements')->assertStatus(403);
    }
}
