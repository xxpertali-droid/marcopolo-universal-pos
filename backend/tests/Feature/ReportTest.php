<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, string $name): User
    {
        return User::create([
            'name' => $name, 'email' => $role.'-'.$name.'@test.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function order(User $cashier, float $total): PosOrder
    {
        $product = Product::create([
            'category_id' => Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'Item', 'sku' => 'ITM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => $total, 'purchase_price' => 3, 'stock_quantity' => 50,
            'low_stock_threshold' => 1, 'is_active' => true,
        ]);

        $order = PosOrder::create([
            'order_number' => 'POS-'.substr(md5(uniqid('', true)), 0, 16), 'user_id' => $cashier->id,
            'subtotal' => $total, 'tax' => 0, 'total' => $total,
            'paid_amount' => $total, 'credit_amount' => 0, 'payment_method' => 'card', 'status' => 'paid',
        ]);

        PosOrderItem::create([
            'pos_order_id' => $order->id, 'product_id' => $product->id,
            'product_name' => 'Item', 'unit_price' => $total, 'quantity' => 1, 'line_total' => $total,
        ]);

        return $order;
    }

    public function test_cashier_performance_aggregates_per_cashier(): void
    {
        $admin = $this->user('admin', 'Admin');
        Sanctum::actingAs($admin);

        $cashier = $this->user('cashier', 'Maya');
        $this->order($cashier, 100.00);
        $this->order($cashier, 50.00);

        $rows = $this->getJson('/api/v1/reports/cashiers')->json('data');
        $maya = collect($rows)->firstWhere('cashier', 'Maya');
        $this->assertEquals(2, $maya['orders_count']);
        $this->assertEquals(150.00, $maya['revenue']);
        $this->assertEquals(75.00, $maya['avg_order']);
    }

    public function test_purchase_report_lists_supplier_purchases(): void
    {
        $admin = $this->user('admin', 'Admin');
        Sanctum::actingAs($admin);

        $supplier = Supplier::create(['name' => 'Fresh Supply Co.', 'phone' => '+1000111222']);
        $supplier->addPurchase(250.00, 'PUR-1', 'Weekly stock', $admin->id);

        $rows = $this->getJson('/api/v1/reports/purchases')->json('data');
        $this->assertCount(1, $rows);
        $this->assertEquals('Fresh Supply Co.', $rows[0]['supplier']);
        $this->assertEquals(250.00, $rows[0]['amount']);
    }

    public function test_purchase_report_is_scoped_to_the_active_business(): void
    {
        Setting::set('business_type', 'restaurant');
        $admin = $this->user('admin', 'Admin');
        Sanctum::actingAs($admin);

        $mine = Supplier::create(['name' => 'Mine Supply', 'phone' => '+1000111222', 'business_type' => 'restaurant']);
        $mine->addPurchase(250.00, 'PUR-MINE', 'Weekly stock', $admin->id);

        $theirs = Supplier::create(['name' => 'Theirs Supply', 'phone' => '+1000111333', 'business_type' => 'grocery']);
        $theirs->addPurchase(999.00, 'PUR-THEIRS', 'Other business', $admin->id);

        $rows = $this->getJson('/api/v1/reports/purchases')->json('data');
        $this->assertCount(1, $rows);
        $this->assertEquals('Mine Supply', $rows[0]['supplier']);
        $this->assertEquals(250.00, $rows[0]['amount']);
    }

    public function test_cashier_cannot_access_reports(): void
    {
        Sanctum::actingAs($this->user('cashier', 'Cash'));
        $this->getJson('/api/v1/reports/cashiers')->assertStatus(403);
        $this->getJson('/api/v1/reports/purchases')->assertStatus(403);
    }
}
