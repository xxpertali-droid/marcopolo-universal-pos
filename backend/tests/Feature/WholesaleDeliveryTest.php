<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wholesale delivery challans (bilty/transport, status flow) and the
 * credit-limit billing gate with permissioned override.
 */
class WholesaleDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'WS Admin', 'email' => 'ws-admin@local.test', 'phone' => '+1000006101',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'WS Cashier', 'email' => 'ws-cashier@local.test', 'phone' => '+1000006102',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'wholesale');
    }

    private function product(float $price = 100): Product
    {
        $cat = Category::create(['name' => 'CH-'.substr(md5(uniqid('', true)), 0, 16), 'slug' => 'ch-'.substr(md5(uniqid('', true)), 0, 16), 'business_type' => 'wholesale']);
        return Product::create([
            'category_id' => $cat->id, 'business_type' => 'wholesale',
            'name' => 'Bulk-'.substr(md5(uniqid('', true)), 0, 16), 'sku' => 'BLK-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => $price, 'wholesale_price' => $price, 'purchase_price' => $price * 0.7,
            'stock_quantity' => 100,
        ]);
    }

    public function test_delivery_challan_create_and_status_flow(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product(120);
        $customer = Customer::create(['name' => 'Challan Customer', 'phone' => '+1000006222', 'price_level' => 'wholesale']);

        $challan = $this->postJson('/api/v1/wholesale/challans', [
            'customer_id' => $customer->id,
            'customer_name' => 'Challan Customer',
            'customer_phone' => '+1000006222',
            'transport_name' => 'Al-Karam Transport',
            'bilty_number' => 'BILTY-9001',
            'vehicle_number' => 'LEB-1234',
            'items' => [
                ['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 10, 'unit_price' => 120],
            ],
        ])->assertStatus(201)->json('data');

        $this->assertMatchesRegularExpression('/^CHL-/', $challan['challan_number']);
        $this->assertEquals(1200, round((float) $challan['total_amount'], 2));
        $this->assertEquals(10, round((float) $challan['total_qty'], 2));
        $this->assertEquals('dispatched', $challan['status']);
        $this->assertEquals('BILTY-9001', $challan['bilty_number']);

        $this->patchJson("/api/v1/wholesale/challans/{$challan['id']}/status", ['status' => 'delivered'])->assertOk();
        $list = $this->getJson('/api/v1/wholesale/challans')->assertOk()->json('data');
        $this->assertSame('delivered', $list[0]['status']);
        $this->assertNotNull($list[0]['delivered_at']);
    }

    public function test_credit_limit_blocks_and_override_allows(): void
    {
        $admin = $this->admin();
        $product = $this->product(100);
        // Customer with a tight credit limit: balance already near it.
        $customer = Customer::create([
            'name' => 'Credit Customer', 'phone' => '+1000006333', 'price_level' => 'wholesale',
            'credit_limit' => 150,
        ]);

        // A credit sale of 2 × 100 = 200 would push balance (0) + 200 over 150.
        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'credit', 'customer_id' => $customer->id,
        ])->assertStatus(422)->assertJsonValidationErrors('customer_id');

        // An admin override (ignore_credit_limit) lets the sale through + audits.
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'credit', 'customer_id' => $customer->id,
            'ignore_credit_limit' => true,
        ])->assertStatus(201);
    }
}
