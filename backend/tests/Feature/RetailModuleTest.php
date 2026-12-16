<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Retail Store vertical module: seasonal promotions (auto-applied at billing),
 * configurable loyalty rules, membership card number, and retail reports
 * (top sellers, variant stock, promotion performance). Routes are gated by the
 * `retail_store` module flag.
 */
class RetailModuleTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Retail Admin', 'email' => 'retail-admin@local.test', 'phone' => '+1000007001',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Retail Cashier', 'email' => 'retail-cashier@local.test', 'phone' => '+1000007002',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'retail');
    }

    private function product(float $price = 100, int $stock = 50): Product
    {
        $cat = Category::create(['name' => 'RetailCat-'.substr(md5(uniqid('', true)), 0, 16), 'slug' => 'rc-'.substr(md5(uniqid('', true)), 0, 16), 'business_type' => 'retail']);
        return Product::create([
            'category_id' => $cat->id, 'business_type' => 'retail',
            'name' => 'Item-'.substr(md5(uniqid('', true)), 0, 16), 'sku' => 'RIT-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => $price, 'purchase_price' => $price * 0.6, 'stock_quantity' => $stock,
        ]);
    }

    public function test_promotion_crud_and_auto_apply_at_billing(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $product = $this->product(200, 20);

        // Create a 10% product promotion.
        $promo = $this->postJson('/api/v1/retail/promotions', [
            'name' => 'Eid Sale', 'type' => 'product', 'target_id' => $product->id,
            'discount_type' => 'percent', 'discount_value' => 10,
            'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addMonth()->toDateString(),
        ])->assertStatus(201)->json('data');

        // Billing auto-applies the promotion: 200 × 0.10 = 20 off.
        Sanctum::actingAs($this->cashier());
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]], // line 400
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');

        $this->assertEquals(40, round((float) $order['promotion_discount'], 2)); // 400 × 10%
        $this->assertEquals($promo['id'], $order['promotion_id']);
        $this->assertLessThan((float) $order['subtotal'], (float) $order['total']);
    }

    public function test_promotion_universally_available_by_module_flag(): void
    {
        Sanctum::actingAs($this->admin());
        // ISOLATED: the retail_store module is live only for the retail vertical.
        Setting::set('business_type', 'grocery');
        $this->getJson('/api/v1/retail/promotions')->assertStatus(403);

        Setting::set('business_type', 'retail');
        $this->getJson('/api/v1/retail/promotions')->assertStatus(200);
    }

    public function test_loyalty_rules_configurable_and_applied(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        // Configure redeem rate: 1 point = 2 currency units.
        $this->putJson('/api/v1/retail/loyalty-rules', ['loyalty_redeem_rate' => 2])->assertOk();

        $customer = Customer::create(['name' => 'Member', 'phone' => '+1000009999', 'loyalty_points' => 50]);
        $product = $this->product(500, 50);

        Sanctum::actingAs($this->cashier());
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash', 'customer_id' => $customer->id, 'redeem_points' => 10,
        ])->assertStatus(201)->json('data');

        // 10 points × 2 rate = 20 discount.
        $this->assertEquals(20, round((float) $order['loyalty_discount'], 2));
    }

    public function test_customer_card_number_persists(): void
    {
        Sanctum::actingAs($this->admin());
        $customer = $this->postJson('/api/v1/customers', [
            'name' => 'Card Holder', 'phone' => '+1000008888', 'card_number' => 'MEM-001',
        ])->assertStatus(201)->json('data');

        $this->assertSame('MEM-001', $customer['card_number']);
    }

    public function test_retail_reports(): void
    {
        $product = $this->product(100, 30);
        ProductVariant::create([
            'product_id' => $product->id, 'name' => 'Red / M', 'price' => 110, 'stock_quantity' => 5,
        ]);

        // A sale so top-selling has data.
        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        Sanctum::actingAs($this->admin());
        $top = $this->getJson('/api/v1/retail/reports/top-selling?days=30')->assertOk()->json('data');
        $this->assertEquals(3, round((float) $top[0]['quantity_sold']));

        $variant = $this->getJson('/api/v1/retail/reports/variant-stock?product_id='.$product->id)->assertOk()->json('data');
        $this->assertCount(1, $variant);
        $this->assertEquals('Red / M', $variant[0]['variant_name']);
        $this->assertEquals(5, (int) $variant[0]['stock_quantity']);

        $this->getJson('/api/v1/retail/reports/promotion-performance')->assertOk();
        $this->getJson('/api/v1/retail/reports/loyalty?days=30')->assertOk();
    }

    public function test_promotion_does_not_apply_outside_date_window(): void
    {
        $product = $this->product(200, 20);
        Sanctum::actingAs($this->admin());
        // Promotion that already ended.
        Promotion::create([
            'name' => 'Old Sale', 'business_type' => 'retail', 'type' => 'product', 'target_id' => $product->id,
            'discount_type' => 'percent', 'discount_value' => 50,
            'start_date' => now()->subDays(30)->toDateString(), 'end_date' => now()->subDay()->toDateString(),
        ]);

        Sanctum::actingAs($this->cashier());
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');

        $this->assertEquals(0, (float) $order['promotion_discount']);
    }
}
