<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomerReportTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin User',
            'email' => 'admin@report.local',
            'phone' => '+1000000099',
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier User',
            'email' => 'cashier@report.local',
            'phone' => '+1000000098',
            'password' => Hash::make('password123'),
            'role' => 'cashier',
            'status' => 'active',
        ]);
    }

    /**
     * A real product so the order's items can carry a product_id and the order
     * is attributed to the active business by inActiveBusiness(). Real orders
     * always reference products; fixtures without one are incomplete.
     */
    private function product(string $sku): Product
    {
        return Product::create([
            'category_id' => Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'Item', 'sku' => $sku,
            'selling_price' => 10, 'purchase_price' => 3, 'stock_quantity' => 50,
            'low_stock_threshold' => 1, 'is_active' => true,
        ]);
    }

    private function item(PosOrder $order, Product $product, float $lineTotal): void
    {
        PosOrderItem::create([
            'pos_order_id' => $order->id, 'product_id' => $product->id,
            'product_name' => 'Item', 'unit_price' => $lineTotal, 'quantity' => 1, 'line_total' => $lineTotal,
        ]);
    }

    public function test_overview_and_performance_aggregates(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $alice = Customer::create(['name' => 'Alice', 'phone' => '+1000000001', 'balance' => 10.00]);
        $bob = Customer::create(['name' => 'Bob', 'phone' => '+1000000002', 'balance' => 0]);

        // Alice: one paid order of 50.00 + a 40.00 payment (balance 10 remains).
        $order = PosOrder::create([
            'order_number' => 'POS-T1',
            'user_id' => $admin->id,
            'customer_id' => $alice->id,
            'subtotal' => 50, 'tax' => 4.38, 'total' => 54.38,
            'paid_amount' => 0, 'credit_amount' => 54.38,
            'payment_method' => 'credit', 'status' => 'paid',
        ]);
        $this->item($order, $this->product('SKU-T1'), 54.38);
        CustomerLedgerEntry::create([
            'customer_id' => $alice->id, 'type' => 'payment', 'amount' => 44.38,
            'balance_after' => 10.00, 'reference' => 'PAY-1',
        ]);

        // Bob: no orders.
        $overview = $this->getJson('/api/v1/reports/customers/overview')->json('data');
        $this->assertEquals(2, $overview['total_customers']);
        $this->assertEquals(1, $overview['active_customers']);
        $this->assertEquals(2, $overview['new_customers']);
        $this->assertEquals(54.38, $overview['total_purchases']);
        $this->assertEquals(10.00, $overview['outstanding_udhaar']);
        $this->assertEquals(44.38, $overview['payments_received']);

        $perf = $this->getJson('/api/v1/reports/customers/performance?per_page=10')->json('data');
        $this->assertEquals(2, $perf['meta']['total']);
        $aliceRow = collect($perf['items'])->firstWhere('name', 'Alice');
        $this->assertEquals(1, $aliceRow['orders_count']);
        $this->assertEquals(54.38, $aliceRow['total_purchases']);
        $this->assertEquals(44.38, $aliceRow['total_payments']);
        $this->assertEquals(10.00, $aliceRow['balance']);
        $this->assertNotNull($aliceRow['last_purchase_at']);
    }

    public function test_balance_filter_and_outstanding(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $alice = Customer::create(['name' => 'Alice', 'phone' => '+1000000001', 'balance' => 10.00]);
        Customer::create(['name' => 'Bob', 'phone' => '+1000000002', 'balance' => 0]);

        $filtered = $this->getJson('/api/v1/reports/customers/performance?balance=1')->json('data');
        $this->assertEquals(1, $filtered['meta']['total']);
        $this->assertEquals('Alice', $filtered['items'][0]['name']);

        $outstanding = $this->getJson('/api/v1/reports/customers/outstanding')->json('data');
        $this->assertCount(1, $outstanding);
        $this->assertEquals(10.00, $outstanding[0]['balance']);
    }

    public function test_top_and_inactive(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $alice = Customer::create(['name' => 'Alice', 'phone' => '+1000000001', 'balance' => 0]);
        $order = PosOrder::create([
            'order_number' => 'POS-T2', 'user_id' => $admin->id, 'customer_id' => $alice->id,
            'subtotal' => 100, 'tax' => 8.75, 'total' => 108.75,
            'paid_amount' => 108.75, 'credit_amount' => 0, 'payment_method' => 'card', 'status' => 'paid',
        ]);
        $this->item($order, $this->product('SKU-T2'), 108.75);

        $top = $this->getJson('/api/v1/reports/customers/top?limit=5')->json('data');
        $this->assertCount(1, $top);
        $this->assertEquals(108.75, $top[0]['total_purchases']);

        // Alice has a recent order, so she is NOT inactive (within 30 days).
        $inactive = $this->getJson('/api/v1/reports/customers/inactive?days=30')->json('data');
        $this->assertCount(0, $inactive);
    }

    public function test_customer_history_includes_orders(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $alice = Customer::create(['name' => 'Alice', 'phone' => '+1000000001', 'balance' => 0]);
        $order = PosOrder::create([
            'order_number' => 'POS-T3', 'user_id' => $admin->id, 'customer_id' => $alice->id,
            'subtotal' => 20, 'tax' => 1.75, 'discount_amount' => 1.00, 'total' => 20.75,
            'paid_amount' => 20.75, 'credit_amount' => 0, 'payment_method' => 'card', 'status' => 'paid',
        ]);
        $this->item($order, $this->product('SKU-T3'), 20.75);

        $history = $this->getJson("/api/v1/reports/customers/{$alice->id}/history")->json('data');
        $this->assertEquals('Alice', $history['customer']['name']);
        $this->assertCount(1, $history['orders']);
        $this->assertEquals('20.75', (string) $history['orders'][0]['total']);
    }

    public function test_customer_reports_are_scoped_to_the_active_business(): void
    {
        Setting::set('business_type', 'restaurant');
        Sanctum::actingAs($this->admin());

        Customer::create(['name' => 'Mine Cust', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16), 'balance' => 100, 'business_type' => 'restaurant']);
        Customer::create(['name' => 'Theirs Cust', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16), 'balance' => 900, 'business_type' => 'grocery']);

        // Overview only counts the active business's customer and balance.
        $this->getJson('/api/v1/reports/customers/overview')
            ->assertOk()
            ->assertJsonPath('data.total_customers', 1)
            ->assertJsonPath('data.outstanding_udhaar', 100);

        // Outstanding list excludes the other business's customer.
        $outstanding = $this->getJson('/api/v1/reports/customers/outstanding')->json('data');
        $this->assertCount(1, $outstanding);
        $this->assertEquals('Mine Cust', $outstanding[0]['name']);

        // Top list excludes the other business's customer.
        $top = $this->getJson('/api/v1/reports/customers/top')->json('data');
        $this->assertEquals(['Mine Cust'], collect($top)->pluck('name')->all());
    }

    public function test_cashier_cannot_access_customer_reports(): void
    {
        Sanctum::actingAs($this->cashier());
        $this->getJson('/api/v1/reports/customers/overview')->assertStatus(403);
        $this->getJson('/api/v1/reports/customers/performance')->assertStatus(403);
    }
}
