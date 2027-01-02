<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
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

    public function test_customer_group_discount_applies_at_checkout(): void
    {
        $product = $this->product(100, 20);
        $group = CustomerGroup::create(['name' => 'VIP', 'code' => 'vip', 'discount_percent' => 10]);
        $customer = Customer::create(['name' => 'VIP Buyer', 'phone' => '+1000007777', 'group_id' => $group->id]);

        Sanctum::actingAs($this->cashier());
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
            'customer_id' => $customer->id,
        ])->assertStatus(201)->json('data');

        // 100 × 2 × (1 − 10%) = 180.
        $this->assertEquals(180, round((float) $order['subtotal'], 2));
    }

    public function test_product_discount_percent_applies_at_checkout(): void
    {
        $product = $this->product(200, 20);
        $product->update(['discount_percent' => 25]);

        Sanctum::actingAs($this->cashier());
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');

        // 200 × (1 − 25%) = 150.
        $this->assertEquals(150, round((float) $order['subtotal'], 2));
    }

    public function test_loyalty_earn_rate_setting_applies(): void
    {
        $product = $this->product(100, 20);
        $customer = Customer::create(['name' => 'Earn Buyer', 'phone' => '+1000007666', 'loyalty_points' => 0]);

        Sanctum::actingAs($this->admin());
        $this->putJson('/api/v1/retail/loyalty-rules', ['loyalty_earn_rate' => 2])->assertOk();

        Sanctum::actingAs($this->cashier());
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
            'customer_id' => $customer->id,
        ])->assertStatus(201)->json('data');

        // Points earned = floor(order total × earn rate). Assert against the
        // actual charged total so this test never depends on (or mutates) the
        // store's tax rate — Setting caches survive a RefreshDatabase rollback.
        $expected = (int) floor((float) $order['total'] * 2);
        $this->assertSame($expected, (int) $customer->fresh()->loyalty_points);
    }

    public function test_loyalty_min_redeem_setting_is_enforced(): void
    {
        $product = $this->product(100, 20);
        $customer = Customer::create(['name' => 'Min Buyer', 'phone' => '+1000007555', 'loyalty_points' => 100]);

        Sanctum::actingAs($this->admin());
        $this->putJson('/api/v1/retail/loyalty-rules', ['loyalty_min_redeem' => 50])->assertOk();

        Sanctum::actingAs($this->cashier());
        // Redeeming fewer than the minimum (50) is rejected.
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
            'customer_id' => $customer->id,
            'redeem_points' => 10,
        ])->assertStatus(422);

        // Redeeming at/above the minimum succeeds.
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
            'customer_id' => $customer->id,
            'redeem_points' => 50,
        ])->assertStatus(201);
    }

    public function test_top_selling_report_excludes_refunded_orders(): void
    {
        $product = $this->product(100, 20);

        Sanctum::actingAs($this->cashier());
        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 4]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data.id');

        // Refund the order — it must drop out of the top-selling report.
        Sanctum::actingAs($this->admin());
        $this->postJson("/api/v1/orders/{$orderId}/refund")->assertStatus(200);

        $top = $this->getJson('/api/v1/retail/reports/top-selling?days=30')->assertOk()->json('data');
        $this->assertEmpty($top);
    }

    public function test_top_selling_report_is_scoped_to_the_active_business_orders(): void
    {
        $product = $this->product(100, 20);
        $cashier = $this->cashier();

        // A sale under another vertical (general) of an untagged product must
        // NOT show up in the retail top-selling report.
        $general = $this->product(100, 20);
        $general->update(['business_type' => null]);

        Setting::set('business_type', 'general');
        Sanctum::actingAs($cashier);
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $general->id, 'quantity' => 9]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        Setting::set('business_type', 'retail');
        Sanctum::actingAs($cashier);
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        Sanctum::actingAs($this->admin());
        $top = $this->getJson('/api/v1/retail/reports/top-selling?days=30')->assertOk()->json('data');
        $this->assertCount(1, $top);
        $this->assertEquals(2, round((float) $top[0]['quantity_sold']));
    }

    public function test_loyalty_report_returns_balance_after(): void
    {
        $customer = Customer::create(['name' => 'Ledger Buyer', 'phone' => '+1000007444', 'loyalty_points' => 30]);
        $customer->accrueLoyalty(50, 'REF-1', 'Earned', null);

        Sanctum::actingAs($this->admin());
        $entries = $this->getJson('/api/v1/retail/reports/loyalty?days=30')->assertOk()->json('data.entries');
        $this->assertNotEmpty($entries);
        // The running balance is read from balance_after (not a missing column).
        $this->assertSame(80, (int) $entries[0]['balance']);
    }

    public function test_bogo_promotion_applies_free_units_at_billing(): void
    {
        $product = $this->product(100, 20);

        Sanctum::actingAs($this->admin());
        // Buy 1 get 1 free: buy_qty=1, get_qty=1.
        $this->postJson('/api/v1/retail/promotions', [
            'name' => 'Buy One Get One', 'type' => 'product', 'target_id' => $product->id,
            'kind' => 'bogo', 'discount_type' => 'percent', 'discount_value' => 0,
            'buy_qty' => 1, 'get_qty' => 1,
            'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addMonth()->toDateString(),
        ])->assertStatus(201);

        Sanctum::actingAs($this->cashier());
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 4]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');

        // 4 units × 100 = 400 line total; 2 free units = 200 discount.
        $this->assertEquals(200, round((float) $order['promotion_discount'], 2));
    }

    public function test_quantity_tier_promotion_only_applies_at_min_quantity(): void
    {
        $product = $this->product(100, 20);

        Sanctum::actingAs($this->admin());
        $this->postJson('/api/v1/retail/promotions', [
            'name' => 'Bulk 5', 'type' => 'product', 'target_id' => $product->id,
            'kind' => 'quantity_tier', 'discount_type' => 'percent', 'discount_value' => 10,
            'min_quantity' => 5,
            'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addMonth()->toDateString(),
        ])->assertStatus(201);

        Sanctum::actingAs($this->cashier());
        // Below the threshold: no discount.
        $below = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 4]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');
        $this->assertEquals(0, (float) $below['promotion_discount']);

        // At the threshold: 10% off 5 × 100 = 50.
        $at = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');
        $this->assertEquals(50, round((float) $at['promotion_discount'], 2));
    }

    // ---- Variant matrix (size × colour) -------------------------------------

    public function test_variant_matrix_creates_size_colour_variants(): void
    {
        $admin = $this->admin();
        $product = $this->product(100, 0);
        $product->update(['barcode' => '890'.substr(md5(uniqid('', true)), 0, 13)]);

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/retail/products/{$product->id}/variant-matrix", [
                'sizes' => ['S', 'M', 'L'],
                'colors' => ['Black', 'Navy'],
                'cells' => [
                    ['size' => 'S', 'color' => 'Black', 'stock' => 4, 'price' => 500],
                    ['size' => 'M', 'color' => 'Navy', 'stock' => 6, 'price' => 550, 'purchase_price' => 300],
                    ['size' => 'L', 'color' => 'Black', 'stock' => 2, 'price' => 600],
                ],
            ]);

        $response->assertStatus(201)->assertJsonPath('data.created', 3);
        $this->assertDatabaseHas('product_variants', ['product_id' => $product->id, 'size' => 'S', 'color' => 'Black', 'stock_quantity' => 4]);
        $this->assertDatabaseHas('product_variants', ['product_id' => $product->id, 'size' => 'M', 'color' => 'Navy', 'stock_quantity' => 6]);

        // Aggregate stock mirrors the matrix (0 + 4 + 6 + 2 = 12).
        $this->assertSame(12, (int) $product->refresh()->stock_quantity);

        // Variant barcode auto-generated when omitted.
        $variant = ProductVariant::where('product_id', $product->id)->where('size', 'S')->first();
        $this->assertNotNull($variant->barcode);
    }

    public function test_variant_matrix_rejects_duplicate_cell_and_barcode(): void
    {
        $admin = $this->admin();
        $product = $this->product(100, 0);

        // Duplicate size/colour cell.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/retail/products/{$product->id}/variant-matrix", [
                'sizes' => ['M'], 'colors' => ['Red'],
                'cells' => [
                    ['size' => 'M', 'color' => 'Red', 'stock' => 1],
                    ['size' => 'M', 'color' => 'Red', 'stock' => 2],
                ],
            ])->assertStatus(422);

        // Duplicate barcode in the payload.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/retail/products/{$product->id}/variant-matrix", [
                'sizes' => ['S', 'M'], 'colors' => ['Red'],
                'cells' => [
                    ['size' => 'S', 'color' => 'Red', 'stock' => 1, 'barcode' => '890123'],
                    ['size' => 'M', 'color' => 'Red', 'stock' => 1, 'barcode' => '890123'],
                ],
            ])->assertStatus(422);
    }

    public function test_variant_matrix_is_scoped_to_retail_business(): void
    {
        // A product belonging to another vertical cannot get a retail matrix.
        $cat = Category::create(['name' => 'GarmentCat', 'slug' => 'gc-x', 'business_type' => 'garments']);
        $garment = Product::create([
            'category_id' => $cat->id, 'business_type' => 'garments',
            'name' => 'Kurta', 'sku' => 'GAR-1', 'selling_price' => 100, 'stock_quantity' => 5,
        ]);

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/retail/products/{$garment->id}/variant-matrix", [
                'sizes' => ['M'], 'colors' => ['Red'],
                'cells' => [['size' => 'M', 'color' => 'Red', 'stock' => 1]],
            ])->assertStatus(403);
    }

    public function test_retail_uses_own_variant_matrix_and_cannot_reach_garments_variant_endpoints(): void
    {
        $admin = $this->admin();
        $product = $this->product(100, 0);

        // Retail's own variant-matrix endpoint stays available (variant_matrix is shared).
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/retail/products/{$product->id}/variant-matrix", [
                'sizes' => ['M'], 'colors' => ['Red'],
                'cells' => [['size' => 'M', 'color' => 'Red', 'stock' => 2, 'price' => 100]],
            ])->assertStatus(201);

        $variant = ProductVariant::where('product_id', $product->id)->firstOrFail();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/retail/reports/variant-stock')
            ->assertOk();

        // Garments-only variant endpoints are gated by garments_store, not variant_matrix.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/garments/products/{$product->id}/variant-matrix", [
                'sizes' => ['M'], 'colors' => ['Red'],
                'cells' => [['size' => 'M', 'color' => 'Red', 'stock' => 1]],
            ])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/garments/variant-stock')
            ->assertStatus(403);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/garments/variants/{$variant->id}/stock", ['change' => 1])
            ->assertStatus(403);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/garments/variants/{$variant->id}/barcode")
            ->assertStatus(403);
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/garments/reports/size-color-sales')
            ->assertStatus(403);
    }

    // ---- Membership tiers (loyalty multiplier) ------------------------------

    public function test_tier_loyalty_multiplier_applies_at_accrual(): void
    {
        $product = $this->product(100, 20);
        $group = CustomerGroup::create(['name' => 'VIP', 'code' => 'vip', 'loyalty_multiplier' => 1.5]);
        $customer = Customer::create(['name' => 'VIP Earn', 'phone' => '+1000007444', 'loyalty_points' => 0, 'group_id' => $group->id]);

        Sanctum::actingAs($this->cashier());
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
            'customer_id' => $customer->id,
        ])->assertStatus(201)->json('data');

        // Base earn rate 1 × 100 total × 1.5 multiplier = 150 points.
        $expected = (int) floor((float) $order['total'] * 1 * 1.5);
        $this->assertSame($expected, (int) $customer->fresh()->loyalty_points);
    }

    public function test_tier_fields_are_exposed_and_persisted(): void
    {
        Sanctum::actingAs($this->admin());
        $group = $this->postJson('/api/v1/customer-groups', [
            'name' => 'Gold', 'code' => 'gold',
            'discount_percent' => 5, 'loyalty_multiplier' => 2, 'tier_min_spend' => 50000,
        ])->assertStatus(201)->json('data');

        $this->assertSame('2.0000', (string) $group['loyalty_multiplier']);
        $this->assertSame('50000.00', (string) $group['tier_min_spend']);

        // The retail loyalty-rules payload surfaces tiers (with the multiplier).
        $rules = $this->getJson('/api/v1/retail/loyalty-rules')->assertOk()->json('data');
        $this->assertTrue(collect($rules['tiers'])->contains('id', $group['id']));
    }

    public function test_tier_multiplier_defaults_to_one_for_untiered_customer(): void
    {
        $product = $this->product(100, 20);
        $customer = Customer::create(['name' => 'Plain', 'phone' => '+1000007333', 'loyalty_points' => 0]);

        Sanctum::actingAs($this->cashier());
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
            'customer_id' => $customer->id,
        ])->assertStatus(201)->json('data');

        // No tier → multiplier 1.0, so points = floor(total × 1 × 1).
        $expected = (int) floor((float) $order['total'] * 1);
        $this->assertSame($expected, (int) $customer->fresh()->loyalty_points);
    }
}
