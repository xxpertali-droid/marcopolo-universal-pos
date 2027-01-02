<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\GarmentsExchange;
use App\Models\GiftVoucher;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\TailoringOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Garments vertical: size × colour variant matrix, season collections +
 * clearance, exchange policy, tailoring orders, gift vouchers and reports.
 */
class GarmentsModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'garments');
    }

    private function admin(): User
    {
        // Idempotent: reused within a test (soldVariant() also needs one) and
        // the fixed email never collides across RefreshDatabase transactions.
        return User::firstOrCreate(
            ['email' => 'admin-garments@example.com'],
            ['name' => 'Garments Admin', 'phone' => '+10000004001', 'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active']
        );
    }

    private function product(array $attrs = []): Product
    {
        $category = Category::firstOrCreate(['name' => 'Apparel', 'slug' => 'apparel']);

        return Product::create(array_merge([
            'category_id' => $category->id,
            'name' => 'T-Shirt',
            'sku' => 'TSH-'.uniqid(),
            'barcode' => '890'.substr(md5(uniqid('', true)), 0, 16),
            'purchase_price' => 300,
            'selling_price' => 600,
            'stock_quantity' => 0,
            'low_stock_threshold' => 5,
            'is_active' => true,
            'business_type' => 'garments',
        ], $attrs));
    }

    private function soldVariant(Product $product, array $vattrs = [], int $daysAgo = 0): array
    {
        $variant = ProductVariant::create(array_merge([
            'product_id' => $product->id,
            'name' => 'Red / M',
            'size' => 'M',
            'color' => 'Red',
            'price' => 600,
            'purchase_price' => 300,
            'stock_quantity' => 10,
            'is_active' => true,
        ], $vattrs));

        $admin = $this->admin();
        $order = PosOrder::create([
            'order_number' => 'POS-G-'.uniqid(),
            'user_id' => $admin->id,
            'subtotal' => 600, 'tax' => 0, 'discount_amount' => 0,
            'total' => 600, 'paid_amount' => 600, 'credit_amount' => 0,
            'payment_method' => 'cash', 'currency' => 'PKR', 'status' => 'paid',
        ]);
        if ($daysAgo > 0) {
            // created_at is not mass-assignable, so set it directly to backdate
            // the sale (used to test the exchange policy window).
            $order->created_at = now()->subDays($daysAgo);
            $order->updated_at = $order->created_at;
            $order->save();
        }
        $item = PosOrderItem::create([
            'pos_order_id' => $order->id,
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'product_name' => $product->name,
            'unit_price' => 600,
            'quantity' => 1,
            'line_total' => 600,
        ]);

        return ['variant' => $variant, 'order' => $order, 'item' => $item];
    }

    // ---- 1. Variant matrix --------------------------------------------------

    public function test_admin_bulk_creates_variant_matrix(): void
    {
        $admin = $this->admin();
        $product = $this->product();

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/garments/products/{$product->id}/variant-matrix", [
                'sizes' => ['S', 'M'],
                'colors' => ['Red', 'Blue'],
                'cells' => [
                    ['size' => 'S', 'color' => 'Red', 'stock' => 5, 'price' => 600],
                    ['size' => 'M', 'color' => 'Blue', 'stock' => 7, 'price' => 650, 'purchase_price' => 320],
                ],
            ]);

        $response->assertStatus(201)->assertJsonPath('data.created', 2);
        $this->assertDatabaseHas('product_variants', ['product_id' => $product->id, 'size' => 'S', 'color' => 'Red', 'stock_quantity' => 5]);
        $this->assertDatabaseHas('product_variants', ['product_id' => $product->id, 'size' => 'M', 'color' => 'Blue', 'stock_quantity' => 7]);

        // Aggregate stock mirrors the matrix (0 + 5 + 7 = 12).
        $this->assertSame(12, (int) $product->refresh()->stock_quantity);

        // Barcode auto-generated for a variant when omitted.
        $variant = ProductVariant::where('product_id', $product->id)->where('color', 'Red')->first();
        $this->assertNotNull($variant->barcode);
    }

    public function test_variant_matrix_rejects_bad_cell(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/garments/products/{$this->product()->id}/variant-matrix", [
                'sizes' => ['M'], 'colors' => ['Red'],
                'cells' => [['size' => 'M', 'color' => 'Red', 'stock' => -1]],
            ])->assertStatus(422);
    }

    // ---- 2. Seasons + clearance --------------------------------------------

    public function test_product_tags_and_clearance_bulk(): void
    {
        $admin = $this->admin();
        $summer = $this->product(['name' => 'Summer Kurta', 'season' => 'Summer', 'is_clearance' => true]);
        $winter = $this->product(['name' => 'Winter Coat', 'season' => 'Winter']);
        $this->product(['name' => 'Plain', 'season' => null, 'is_clearance' => false]);

        // Tag a product.
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/garments/products/{$winter->id}/tags", ['season' => 'Winter', 'is_clearance' => true])
            ->assertStatus(200)
            ->assertJsonPath('data.season', 'Winter');

        // Bulk clearance applies to clearance-tagged items only.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/garments/clearance', ['discount_percent' => 30])
            ->assertStatus(200)
            ->assertJsonPath('data.updated', 2); // Summer (tagged) + Winter (just tagged)

        $this->assertSame(30.0, (float) $summer->refresh()->discount_percent);
        $this->assertSame(30.0, (float) $winter->refresh()->discount_percent);
    }

    // ---- 3. Exchange policy -------------------------------------------------

    public function test_exchange_policy_default_and_update(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/garments/exchange-policy')
            ->assertStatus(200)
            ->assertJsonPath('data.exchange_days', 7);

        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/garments/exchange-policy', ['exchange_days' => 14])
            ->assertStatus(200)
            ->assertJsonPath('data.exchange_days', 14);
    }

    public function test_exchange_within_policy_restocks_and_records(): void
    {
        $admin = $this->admin();
        $product = $this->product();
        $replacement = ProductVariant::create([
            'product_id' => $product->id, 'name' => 'Blue / L', 'size' => 'L', 'color' => 'Blue',
            'price' => 700, 'stock_quantity' => 5, 'is_active' => true,
        ]);
        $product->adjustStock(5, 'restock', 'seed', null, null);

        $sold = $this->soldVariant($product, ['price' => 600]);
        $originalQty = (int) $sold['variant']->stock_quantity; // 10

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/garments/exchanges', [
                'pos_order_item_id' => $sold['item']->id,
                'exchange_type' => 'exchange',
                'exchanged_with_variant_id' => $replacement->id,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.exchange_type', 'exchange')
            ->assertJsonPath('data.collected_amount', '100.00'); // 700 - 600

        // Original variant restocked (10 + 1), replacement decremented (5 - 1).
        $this->assertSame($originalQty + 1, (int) $sold['variant']->fresh()->stock_quantity);
        $this->assertSame(4, (int) $replacement->fresh()->stock_quantity);
        $this->assertDatabaseHas('garments_exchanges', ['pos_order_item_id' => $sold['item']->id, 'status' => 'approved']);
    }

    public function test_exchange_blocked_after_window_without_override(): void
    {
        $admin = $this->admin();
        $product = $this->product();
        Setting::set('exchange_days', 7);

        // Sale 10 days ago -> outside the 7-day window.
        $sold = $this->soldVariant($product, [], daysAgo: 10);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/garments/exchanges', [
                'pos_order_item_id' => $sold['item']->id,
                'exchange_type' => 'return',
            ])->assertStatus(422);

        // An explicit admin override lets it through.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/garments/exchanges', [
                'pos_order_item_id' => $sold['item']->id,
                'exchange_type' => 'return',
                'is_override' => true,
            ])->assertStatus(201)
            ->assertJsonPath('data.is_override', true);
    }

    // ---- 4. Tailoring -------------------------------------------------------

    public function test_tailoring_order_lifecycle(): void
    {
        $admin = $this->admin();

        $created = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/garments/tailoring', [
                'customer_name' => 'Fatima',
                'customer_phone' => '+923001112233',
                'description' => 'Suit alteration',
                'measurements' => ['chest' => 38, 'waist' => 32, 'length' => 42],
                'delivery_date' => now()->addDays(5)->toDateString(),
                'charges' => 1500,
                'advance_paid' => 500,
            ]);

        $created->assertStatus(201)
            ->assertJsonPath('data.status', 'received')
            ->assertJsonPath('data.balance_due', '1000.00');

        $id = $created->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/garments/tailoring/{$id}/advance", ['amount' => 500])
            ->assertStatus(200)
            ->assertJsonPath('data.advance_paid', '1000.00')
            ->assertJsonPath('data.balance_due', '500.00');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/garments/tailoring/{$id}/status", ['status' => 'in_progress'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'in_progress');

        $this->assertDatabaseHas('tailoring_orders', ['id' => $id, 'status' => 'in_progress']);
    }

    public function test_tailoring_requires_customer(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/garments/tailoring', ['description' => 'No customer'])
            ->assertStatus(422);
    }

    // ---- 5. Gift vouchers ---------------------------------------------------

    public function test_gift_voucher_issue_and_redeem(): void
    {
        $admin = $this->admin();

        $issued = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/garments/gift-vouchers', ['issued_to' => 'Ayesha', 'value' => 2000])
            ->assertStatus(201)
            ->assertJsonPath('data.balance', '2000.00');

        $code = $issued->json('data.code');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/garments/gift-vouchers/redeem', ['code' => $code, 'amount' => 1500])
            ->assertStatus(200)
            ->assertJsonPath('data.balance', '500.00');

        // Over-redeem is refused.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/garments/gift-vouchers/redeem', ['code' => $code, 'amount' => 600])
            ->assertStatus(422);

        // Redeeming the rest marks it redeemed.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/garments/gift-vouchers/redeem', ['code' => $code, 'amount' => 500])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'redeemed');
    }

    public function test_gift_voucher_rejects_unknown_code(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/garments/gift-vouchers/redeem', ['code' => 'NOPE', 'amount' => 100])
            ->assertStatus(422);
    }

    // ---- 6. Reports ---------------------------------------------------------

    public function test_size_color_sales_and_dead_stock_reports(): void
    {
        $admin = $this->admin();
        $product = $this->product();
        $sold = $this->soldVariant($product, ['size' => 'M', 'color' => 'Red', 'price' => 600]);
        $this->product(['name' => 'Dead Kurta', 'stock_quantity' => 8]);

        $sizeColor = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/garments/reports/size-color-sales')
            ->assertStatus(200);
        $this->assertEquals(600.0, (float) collect($sizeColor->json('data.rows'))->first()['revenue']);

        $dead = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/garments/reports/dead-stock')
            ->assertStatus(200);
        $names = collect($dead->json('data.products'))->pluck('name');
        $this->assertTrue($names->contains('Dead Kurta'));
        $this->assertFalse($names->contains($product->name)); // sold, not dead
    }

    public function test_collection_stock_report(): void
    {
        $admin = $this->admin();
        $this->product(['name' => 'Summer Kurta', 'season' => 'Summer', 'stock_quantity' => 10, 'purchase_price' => 200]);
        $this->product(['name' => 'Summer Shawl', 'season' => 'Summer', 'stock_quantity' => 5, 'purchase_price' => 100]);

        $r = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/garments/reports/collection-stock')
            ->assertStatus(200);

        $summer = collect($r->json('data.rows'))->firstWhere('season', 'Summer');
        $this->assertEquals(15, (int) $summer['stock_quantity']);
        $this->assertEquals(2500, (float) $summer['stock_value']);
    }

    // ---- 7. Module availability: garments routes are isolated to garments ---
    // Garments routes are gated by garments-only module flags (garments_store,
    // exchange_policy, tailoring, gift_vouchers, ...), which are enabled only for
    // the garments vertical (see BusinessType::modules()). A non-garments vertical
    // (retail) is rejected with 403; retail keeps its own /retail variant endpoints.

    public function test_garments_routes_available_across_business_types(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/garments/exchanges')
            ->assertOk();

        // ISOLATED: a non-garments vertical (retail) is rejected (403).
        Setting::set('business_type', 'retail');
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/garments/exchanges')
            ->assertStatus(403);
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/garments/gift-vouchers')
            ->assertStatus(403);
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/garments/tailoring')
            ->assertStatus(403);
    }

    public function test_variant_matrix_garments_endpoints_are_isolated_to_garments_vertical(): void
    {
        $admin = $this->admin();
        $product = $this->product(['stock_quantity' => 0]);
        $matrixPayload = [
            'sizes' => ['M'],
            'colors' => ['Red'],
            'cells' => [
                ['size' => 'M', 'color' => 'Red', 'stock' => 4, 'price' => 600, 'purchase_price' => 300],
            ],
        ];

        // Garments vertical: all five garments variant-matrix endpoints work.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/garments/products/{$product->id}/variant-matrix", $matrixPayload)
            ->assertStatus(201);

        $variant = ProductVariant::where('product_id', $product->id)->firstOrFail();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/garments/variant-stock')
            ->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/garments/variants/{$variant->id}/stock", ['change' => 1, 'reason' => 'Restock'])
            ->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/garments/variants/{$variant->id}/barcode")
            ->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/garments/reports/size-color-sales')
            ->assertOk();

        // Retail vertical shares variant_matrix but must NOT reach garments-only
        // endpoints (they are gated by garments_store, not variant_matrix).
        Setting::set('business_type', 'retail');
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/garments/products/{$product->id}/variant-matrix", $matrixPayload)
            ->assertStatus(403);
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
}
