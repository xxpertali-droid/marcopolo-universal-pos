<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Loyalty points — accrual on sale, redemption as a checkout discount, ledger,
 * balance endpoint, and refund reversal. 1 point = 1 currency unit.
 */
class LoyaltyRedemptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Setting::set('tax_rate', '0');
    }

    private function user(string $role = 'cashier'): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-loy@test.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function product(int $price = 100, int $stock = 20): Product
    {
        return Product::create([
            'category_id' => Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'Item', 'sku' => 'LOY-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => $price, 'purchase_price' => 50, 'stock_quantity' => $stock,
            'low_stock_threshold' => 1, 'is_active' => true,
        ]);
    }

    private function customer(int $points = 0): Customer
    {
        return Customer::create([
            'name' => 'Loyal Customer', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'balance' => 0, 'loyalty_points' => $points,
        ]);
    }

    public function test_sale_accrues_loyalty_points_and_writes_ledger(): void
    {
        Sanctum::actingAs($this->user());
        $product = $this->product(price: 100);
        $customer = $this->customer();

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
            'customer_id' => $customer->id,
        ])->assertStatus(201);

        // 100 total (tax 0) → floor(100) = 100 points earned; balance updated.
        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'loyalty_points' => 100, 'total_spent' => '100.00']);
        $this->assertDatabaseHas('customer_loyalty_ledger', [
            'customer_id' => $customer->id, 'type' => 'earned', 'points' => 100, 'balance_after' => 100,
        ]);
    }

    public function test_checkout_redeems_points_for_discount_and_deducts_balance(): void
    {
        Sanctum::actingAs($this->user());
        $product = $this->product(price: 100);
        $customer = $this->customer(points: 300);

        $r = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
            'customer_id' => $customer->id,
            'redeem_points' => 40,
        ])->assertStatus(201);

        $this->assertSame('40.00', $r->json('data.loyalty_discount'));
        $this->assertSame(40, $r->json('data.loyalty_points_used'));
        $this->assertSame('60.00', $r->json('data.total')); // 100 - 40

        // Balance 300 - 40 (redeemed) + 60 (earned on the 60.00 charged) = 320.
        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'loyalty_points' => 320]);
        $this->assertDatabaseHas('customer_loyalty_ledger', [
            'customer_id' => $customer->id, 'type' => 'redeemed', 'points' => -40, 'balance_after' => 260,
        ]);
        $this->assertDatabaseHas('customer_loyalty_ledger', [
            'customer_id' => $customer->id, 'type' => 'earned', 'points' => 60, 'balance_after' => 320,
        ]);
    }

    public function test_redeeming_more_than_balance_is_rejected(): void
    {
        Sanctum::actingAs($this->user());
        $product = $this->product();
        $customer = $this->customer(points: 10);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
            'customer_id' => $customer->id,
            'redeem_points' => 11,
        ])->assertStatus(422);

        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'loyalty_points' => 10]);
    }

    public function test_redeeming_requires_a_customer(): void
    {
        Sanctum::actingAs($this->user());
        $product = $this->product();

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
            'redeem_points' => 10,
        ])->assertStatus(422);
    }

    public function test_discount_plus_points_cannot_exceed_subtotal(): void
    {
        Sanctum::actingAs($this->user());
        $product = $this->product(price: 100);
        $customer = $this->customer(points: 500);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
            'customer_id' => $customer->id,
            'discount' => 80,
            'redeem_points' => 30, // 80 + 30 > 100
        ])->assertStatus(422);
    }

    public function test_loyalty_endpoint_returns_balance_and_history(): void
    {
        $cashier = $this->user();
        Sanctum::actingAs($cashier);
        $customer = $this->customer(points: 25);
        $customer->accrueLoyalty(150, 'REF-EARN', 'Earned', $cashier->id);

        $r = $this->getJson('/api/v1/customers/'.$customer->id.'/loyalty')->assertStatus(200);
        $this->assertSame(175, $r->json('data.balance')); // 25 + 150
        $this->assertSame(150, $r->json('data.total_earned'));
        $this->assertGreaterThanOrEqual(1, count($r->json('data.entries')));
    }

    public function test_refund_claws_back_earned_points_and_returns_redeemed_points(): void
    {
        $admin = $this->user('admin');
        $cashier = $this->user();
        Sanctum::actingAs($cashier);
        $product = $this->product(price: 100);
        $customer = $this->customer(points: 200);

        // Sale redeems 20 and earns floor(80) = 80 → balance 200 - 20 + 80 = 260.
        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
            'customer_id' => $customer->id,
            'redeem_points' => 20,
        ])->assertStatus(201)->json('data.id');

        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'loyalty_points' => 260]);

        // Refund: return the 20 redeemed + claw back the 80 earned → back to 200.
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/orders/{$orderId}/refund")->assertStatus(200);

        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'loyalty_points' => 200]);
        $this->assertDatabaseHas('customer_loyalty_ledger', [
            'customer_id' => $customer->id, 'type' => 'earned', 'points' => 20, 'balance_after' => 280,
        ]);
        $this->assertDatabaseHas('customer_loyalty_ledger', [
            'customer_id' => $customer->id, 'type' => 'redeemed', 'points' => -80, 'balance_after' => 200,
        ]);
    }

    public function test_loyalty_is_cashier_accessible_at_checkout(): void
    {
        // A cashier can both accrue (sale) and read the loyalty balance.
        Sanctum::actingAs($this->user());
        $product = $this->product();
        $customer = $this->customer(points: 5);

        $this->getJson('/api/v1/customers/'.$customer->id.'/loyalty')->assertStatus(200);
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
            'customer_id' => $customer->id,
            'redeem_points' => 5,
        ])->assertStatus(201);
    }
}
