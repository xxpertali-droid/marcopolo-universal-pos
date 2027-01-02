<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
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
 * Business-intelligence reports: inventory turnover / stock ageing, supplier
 * performance, customer lifetime value. All scoped to the active business.
 */
class BiReportsTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@bi.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function product(string $name, int $stock = 10, float $cost = 40, ?string $bt = null): Product
    {
        return Product::create([
            'category_id' => Category::create(['name' => $name.'-cat', 'slug' => strtolower($name).'-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => $name, 'sku' => strtoupper(substr($name, 0, 3)).'-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 100, 'purchase_price' => $cost, 'stock_quantity' => $stock,
            'low_stock_threshold' => 1, 'is_active' => true, 'business_type' => $bt,
        ]);
    }

    private function paidOrder(User $cashier, Product $product, ?int $customerId = null): PosOrder
    {
        $order = PosOrder::create([
            'order_number' => 'POS-'.substr(md5(uniqid('', true)), 0, 16),
            'user_id' => $cashier->id, 'customer_id' => $customerId,
            'subtotal' => 100, 'tax' => 0, 'discount_amount' => 0, 'total' => 100,
            'paid_amount' => 100, 'credit_amount' => 0, 'payment_method' => 'cash',
            'currency' => 'PKR', 'status' => 'paid',
        ]);
        PosOrderItem::create([
            'pos_order_id' => $order->id, 'product_id' => $product->id,
            'product_name' => $product->name, 'unit_price' => 100, 'quantity' => 1, 'line_total' => 100,
        ]);

        return $order;
    }

    public function test_inventory_turnover_identifies_fast_and_dead_stock(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        // Fast: 2 units on hand, 5 sold in the window → ~12 days to sell (fresh).
        $fast = $this->product('Fast', stock: 2);
        $dead = $this->product('Dead', stock: 50);
        for ($i = 0; $i < 5; $i++) {
            $this->paidOrder($admin, $fast);
        }

        $r = $this->getJson('/api/v1/reports/inventory-turnover')->assertOk();
        $rows = collect($r->json('data.rows'))->keyBy('name');

        $this->assertSame('fresh', $rows['Fast']['age_bucket']);
        $this->assertSame('dead', $rows['Dead']['age_bucket']);
        $this->assertSame(5, (int) $rows['Fast']['units_sold']);
        $this->assertSame(0, (int) $rows['Dead']['units_sold']);
        // Stock value uses purchase cost.
        $this->assertSame(2000, (int) $rows['Dead']['stock_value']);
        $this->assertSame(1, $r->json('data.totals.dead_stock_count'));
    }

    public function test_supplier_performance_aggregates_purchases(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $product = $this->product('Purchased');
        $supplier = Supplier::create(['name' => 'Acme Supplies', 'business_type' => 'retail']);
        Setting::set('business_type', 'retail');

        $purchase = Purchase::create([
            'supplier_id' => $supplier->id, 'user_id' => $admin->id,
            'subtotal' => 1000, 'tax' => 0, 'total' => 1000, 'status' => 'received',
            'purchase_date' => now()->toDateString(),
        ]);
        PurchaseItem::create([
            'purchase_id' => $purchase->id, 'product_id' => $product->id,
            'product_name' => $product->name, 'quantity' => 10, 'received_quantity' => 10,
            'unit_cost' => 100, 'line_total' => 1000,
        ]);

        $r = $this->getJson('/api/v1/reports/supplier-performance')->assertOk();
        $row = collect($r->json('data.rows'))->firstWhere('name', 'Acme Supplies');

        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row['orders_count']);
        $this->assertSame(1000, (int) $row['total_purchased']);
    }

    public function test_customer_lifetime_value_reports_spend_and_recency(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $customer = Customer::create(['name' => 'Loyal Buyer', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 12)]);
        $product = $this->product('LTV Product');
        $this->paidOrder($admin, $product, $customer->id);
        $this->paidOrder($admin, $product, $customer->id);

        $r = $this->getJson('/api/v1/reports/customer-lifetime-value')->assertOk();
        $row = collect($r->json('data.rows'))->firstWhere('customer_id', $customer->id);

        $this->assertNotNull($row);
        $this->assertSame(2, (int) $row['orders_count']);
        $this->assertSame(200, (int) $row['lifetime_spend']);
        $this->assertSame(100, (int) $row['avg_order_value']);
        $this->assertSame('active', $row['recency_tier']);
    }

    public function test_bi_reports_are_admin_only(): void
    {
        Sanctum::actingAs($this->user('cashier'));

        $this->getJson('/api/v1/reports/inventory-turnover')->assertStatus(403);
        $this->getJson('/api/v1/reports/supplier-performance')->assertStatus(403);
        $this->getJson('/api/v1/reports/customer-lifetime-value')->assertStatus(403);
    }
}
