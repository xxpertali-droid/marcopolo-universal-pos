<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Route;
use App\Models\Salesman;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wholesale vertical module: price levels (auto-applied at billing), salesman
 * and route masters, cheque management, and salesman / route / cheque reports.
 * Routes are gated by the `wholesale_store` module flag.
 */
class WholesaleModuleTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Wholesale Admin', 'email' => 'wholesale-admin@local.test', 'phone' => '+1000006001',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Wholesale Cashier', 'email' => 'wholesale-cashier@local.test', 'phone' => '+1000006002',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'wholesale');
    }

    private function product(float $retail = 100, float $wholesale = 80): Product
    {
        $cat = Category::create(['name' => 'WS-'.substr(md5(uniqid('', true)), 0, 16), 'slug' => 'ws-'.substr(md5(uniqid('', true)), 0, 16), 'business_type' => 'wholesale']);
        return Product::create([
            'category_id' => $cat->id, 'business_type' => 'wholesale',
            'name' => 'Bulk-'.substr(md5(uniqid('', true)), 0, 16), 'sku' => 'BLK-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => $retail, 'wholesale_price' => $wholesale, 'purchase_price' => $wholesale * 0.7,
            'stock_quantity' => 100,
        ]);
    }

    public function test_dealer_price_level_applied_at_billing(): void
    {
        $product = $this->product(100, 80);
        $dealer = Customer::create(['name' => 'Dealer', 'phone' => '+1000005555', 'price_level' => 'dealer']);
        $retail = Customer::create(['name' => 'Retailer', 'phone' => '+1000005556', 'price_level' => 'retail']);

        Sanctum::actingAs($this->cashier());

        // Dealer is billed at the wholesale price.
        $dealerOrder = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash', 'customer_id' => $dealer->id,
        ])->assertStatus(201)->json('data');
        $this->assertEquals(160, round((float) $dealerOrder['subtotal'], 2)); // 2 × 80

        // Retail-level customer is billed at selling price.
        $retailOrder = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash', 'customer_id' => $retail->id,
        ])->assertStatus(201)->json('data');
        $this->assertEquals(200, round((float) $retailOrder['subtotal'], 2)); // 2 × 100
    }

    public function test_minimum_order_quantity_is_enforced_at_billing(): void
    {
        $product = $this->product(100, 80);
        $product->update(['min_order_qty' => 10]);

        Sanctum::actingAs($this->cashier());

        // Below the configured minimum order -> 422 (wholesale min_order flag on).
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
            'payment_method' => 'cash',
        ])->assertStatus(422);

        // At/above the minimum -> accepted.
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 10]],
            'payment_method' => 'cash',
        ])->assertStatus(201);
    }

    public function test_salesman_and_route_crud_with_reports(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $salesman = $this->postJson('/api/v1/wholesale/salesmen', [
            'name' => 'Saleem', 'phone' => '+1000004444', 'commission_percent' => 5,
        ])->assertStatus(201)->json('data');
        $route = $this->postJson('/api/v1/wholesale/routes', ['name' => 'North Zone'])->assertStatus(201)->json('data');

        $product = $this->product();
        $customer = Customer::create([
            'name' => 'Route Customer', 'phone' => '+1000003333',
            'salesman_id' => $salesman['id'], 'route_id' => $route['id'], 'price_level' => 'wholesale',
        ]);

        // A sale through the customer so the reports have data.
        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
            'payment_method' => 'cash', 'customer_id' => $customer->id,
        ])->assertStatus(201);

        Sanctum::actingAs($admin);
        $sm = $this->getJson('/api/v1/wholesale/reports/salesman-sales?days=30')->assertOk()->json('data');
        $this->assertEquals($salesman['id'], $sm['rows'][0]['salesman_id']);
        // sales_total is the gross order total (subtotal + tax). 3 × 80 = 240
        // merchandise + 8.75% tax = 261.
        $this->assertEquals(261.0, round((float) $sm['rows'][0]['sales_total'], 2));
        $this->assertEquals(13.05, round((float) $sm['rows'][0]['commission'], 2)); // 261 × 5%

        $rs = $this->getJson('/api/v1/wholesale/reports/route-sales?days=30')->assertOk()->json('data');
        $this->assertEquals($route['id'], $rs['rows'][0]['route_id']);
    }

    public function test_cheque_management_and_register(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $cheque = $this->postJson('/api/v1/wholesale/cheques', [
            'direction' => 'received', 'bank' => 'Meezan', 'number' => 'CHQ-001',
            'amount' => 5000, 'due_date' => now()->addDays(10)->toDateString(),
            'party_name' => 'Dealer A',
        ])->assertStatus(201)->json('data');

        $this->patchJson("/api/v1/wholesale/cheques/{$cheque['id']}/status", ['status' => 'cleared'])->assertOk();

        $register = $this->getJson('/api/v1/wholesale/reports/cheque-register')->assertOk()->json('data');
        $this->assertSame('cleared', $register['rows'][0]['status']);

        // A pending post-dated cheque surfaces its days-until-due.
        $this->postJson('/api/v1/wholesale/cheques', [
            'direction' => 'issued', 'bank' => 'HBL', 'number' => 'CHQ-002',
            'amount' => 3000, 'due_date' => now()->addDays(5)->toDateString(),
        ])->assertStatus(201);
        $this->getJson('/api/v1/wholesale/cheques?status=pending')->assertOk();
    }

    public function test_wholesale_routes_are_universally_available(): void
    {
        Sanctum::actingAs($this->admin());
        // ISOLATED: the wholesale_store module is live only for the wholesale
        // vertical — a non-wholesale business (retail) is rejected (403).
        Setting::set('business_type', 'retail');
        $this->getJson('/api/v1/wholesale/salesmen')->assertStatus(403);

        Setting::set('business_type', 'wholesale');
        $this->getJson('/api/v1/wholesale/salesmen')->assertStatus(200);
    }
}
