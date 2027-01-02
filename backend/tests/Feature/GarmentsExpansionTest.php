<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\GarmentCommissionRecord;
use App\Models\GarmentCommissionRule;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Garments vertical expansion: masters, variant matrix + barcode, seasonal
 * pricing / markdowns, tailoring (measurements, custom orders, alterations,
 * payments), fabric inventory, production, purchase planning, store transfers,
 * commissions, consignment, merchandising and apparel reports.
 */
class GarmentsExpansionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'garments');
    }

    private function admin(): User
    {
        return User::firstOrCreate(
            ['email' => 'admin-garments-exp@example.com'],
            ['name' => 'Garments Admin', 'phone' => '+10000005001', 'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active']
        );
    }

    private function product(array $attrs = []): Product
    {
        $category = Category::firstOrCreate(['name' => 'Apparel', 'slug' => 'apparel']);

        return Product::create(array_merge([
            'category_id' => $category->id,
            'name' => 'T-Shirt',
            'sku' => 'TSH-'.substr(md5(uniqid('', true)), 0, 10),
            'barcode' => '890'.substr(md5(uniqid('', true)), 0, 12),
            'purchase_price' => 300,
            'selling_price' => 600,
            'stock_quantity' => 0,
            'low_stock_threshold' => 5,
            'is_active' => true,
            'business_type' => 'garments',
        ], $attrs));
    }

    private function variant(Product $product, array $attrs = []): ProductVariant
    {
        return ProductVariant::create(array_merge([
            'product_id' => $product->id,
            'name' => 'Black / M',
            'size' => 'M',
            'color' => 'Black',
            'sku' => 'V-'.substr(md5(uniqid('', true)), 0, 8),
            'barcode' => '8901'.substr(md5(uniqid('', true)), 0, 12),
            'price' => 600,
            'purchase_price' => 300,
            'stock_quantity' => 10,
            'is_active' => true,
        ], $attrs));
    }

    private function supplier(): Supplier
    {
        return Supplier::firstOrCreate(['name' => 'Fabric House'], ['phone' => '+10000005002', 'business_type' => 'garments']);
    }

    // ---- Masters -------------------------------------------------------------

    public function test_garments_masters_crud(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/sizes', ['name' => 'M', 'sort_order' => 2])
            ->assertStatus(201)->assertJsonPath('data.name', 'M');
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/colors', ['name' => 'Black', 'hex' => '#000000'])
            ->assertStatus(201)->assertJsonPath('data.hex', '#000000');
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/fabrics', ['name' => 'Cotton', 'unit' => 'meter', 'cost_per_unit' => 450])
            ->assertStatus(201)->assertJsonPath('data.name', 'Cotton');
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/styles', ['name' => 'Kurta'])
            ->assertStatus(201);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/collections', ['name' => 'Summer 26', 'season' => 'Summer', 'year' => 2026])
            ->assertStatus(201);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/size-charts', [
            'name' => 'Kurta chart', 'unit' => 'inch',
            'rows' => [['size' => 'S', 'chest' => 38], ['size' => 'M', 'chest' => 40]],
        ])->assertStatus(201);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/sizes')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/colors')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/fabrics')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/styles')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/collections')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/size-charts')->assertOk()->assertJsonCount(1, 'data');

        // Update + delete a size.
        $size = \App\Models\GarmentSize::first();
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/garments/sizes/{$size->id}", ['name' => 'Medium'])
            ->assertOk()->assertJsonPath('data.name', 'Medium');
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/garments/sizes/{$size->id}")->assertOk();
        $this->assertDatabaseMissing('garment_sizes', ['id' => $size->id]);
    }

    // ---- Variant matrix + barcode -------------------------------------------

    public function test_variant_matrix_gives_each_combination_independent_sku_barcode_stock_and_price(): void
    {
        $admin = $this->admin();
        $product = $this->product();

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/garments/products/{$product->id}/variant-matrix", [
                'sizes' => ['S', 'M', 'L', 'XL'],
                'colors' => ['Black', 'White', 'Blue'],
                'cells' => [
                    ['size' => 'S', 'color' => 'Black', 'stock' => 3, 'price' => 600, 'purchase_price' => 300],
                    ['size' => 'M', 'color' => 'Black', 'stock' => 4, 'price' => 610, 'purchase_price' => 305],
                    ['size' => 'M', 'color' => 'White', 'stock' => 5, 'price' => 620, 'purchase_price' => 310],
                    ['size' => 'L', 'color' => 'Blue', 'stock' => 6, 'price' => 630, 'purchase_price' => 315],
                ],
            ]);

        $response->assertStatus(201)->assertJsonPath('data.created', 4);
        $variants = $product->variants()->get();
        $this->assertCount(4, $variants);
        $this->assertCount(4, $variants->pluck('sku')->unique());
        $this->assertCount(4, $variants->pluck('barcode')->filter()->unique());
        $this->assertSame(18, (int) $product->refresh()->stock_quantity);

        $blackM = $variants->first(fn ($v) => $v->size === 'M' && $v->color === 'Black');
        $this->assertSame(4, (int) $blackM->stock_quantity);
        $this->assertSame(610.0, (float) $blackM->price);

        // Adjust a single variant: only that combination changes, aggregate follows.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/garments/variants/{$blackM->id}/stock", ['change' => -2, 'reason' => 'Damaged'])
            ->assertOk()->assertJsonPath('data.stock_quantity', 2);
        $this->assertSame(16, (int) $product->refresh()->stock_quantity);

        // Cannot reduce below zero.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/garments/variants/{$blackM->id}/stock", ['change' => -99])
            ->assertStatus(422);

        // Variant stock list scopes to the active business.
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/variant-stock')
            ->assertOk()->assertJsonCount(4, 'data');
    }

    public function test_barcode_lookup_resolves_variant_code(): void
    {
        $admin = $this->admin();
        $product = $this->product();
        $variant = $this->variant($product, ['barcode' => 'VAR-UNIQUE-123', 'stock_quantity' => 7]);

        $r = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/products/lookup?code=VAR-UNIQUE-123')
            ->assertOk();

        $r->assertJsonPath('data.id', $product->id)
            ->assertJsonPath('data.matched_variant_id', $variant->id);

        // A product-level barcode still resolves with no matched variant.
        $plain = $this->product(['barcode' => 'PROD-PLAIN-1']);
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/products/lookup?code=PROD-PLAIN-1')
            ->assertOk()
            ->assertJsonMissingPath('data.matched_variant_id');
    }

    // ---- Seasonal pricing + markdowns ----------------------------------------

    public function test_seasonal_price_and_markdown_apply_and_end(): void
    {
        $admin = $this->admin();
        $product = $this->product(['season' => 'Summer', 'name' => 'Summer Kurta']);

        $rule = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/seasonal-prices', [
            'name' => 'Summer sale', 'season' => 'Summer', 'discount_percent' => 20,
        ])->assertStatus(201)->json('data');

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/garments/seasonal-prices/{$rule['id']}/apply")
            ->assertOk()->assertJsonPath('data.updated', 1);
        $this->assertSame(20.0, (float) $product->refresh()->discount_percent);

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/garments/seasonal-prices/{$rule['id']}/end")
            ->assertOk()->assertJsonPath('data.status', 'ended');
        $this->assertSame(0.0, (float) $product->refresh()->discount_percent);

        // Variant-scope markdown.
        $variant = $this->variant($product, ['discount_percent' => 0]);
        $md = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/markdowns', [
            'name' => 'Last size', 'scope' => 'variant', 'variant_id' => $variant->id, 'discount_percent' => 15,
        ])->assertStatus(201)->json('data');

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/garments/markdowns/{$md['id']}/apply")
            ->assertOk()->assertJsonPath('data.updated', 1);
        $this->assertSame(15.0, (float) $variant->refresh()->discount_percent);

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/garments/markdowns/{$md['id']}/end")->assertOk();
        $this->assertSame(0.0, (float) $variant->refresh()->discount_percent);
    }

    public function test_pos_sale_bills_variant_markdown_and_deducts_exact_variant_stock(): void
    {
        $admin = $this->admin();
        $product = $this->product(['selling_price' => 600]);
        $variant = $this->variant($product, ['price' => 600, 'stock_quantity' => 5, 'discount_percent' => 25]);
        $product->adjustStock(5, 'restock', 'seed');

        $r = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        // 600 - 25% = 450 × 2 = 900 subtotal.
        $this->assertSame(900.0, (float) $r->json('data.subtotal'));
        $this->assertSame(3, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(3, (int) $product->refresh()->stock_quantity);
    }

    // ---- Tailoring: measurements, custom orders, alterations, payments ------

    public function test_tailoring_measurement_profiles_custom_orders_alterations_and_payments(): void
    {
        $admin = $this->admin();

        $profile = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/measurement-profiles', [
            'customer_name' => 'Fatima', 'profile_name' => 'Eid suit',
            'measurements' => ['chest' => 38, 'waist' => 32, 'length' => 42], 'is_default' => true,
        ])->assertStatus(201)->json('data');

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/measurement-profiles')
            ->assertOk()->assertJsonCount(1, 'data');

        $custom = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/custom-orders', [
            'customer_name' => 'Fatima',
            'measurement_profile_id' => $profile['id'],
            'design_instructions' => 'Embroidered neckline',
            'quantity' => 2,
            'unit_price' => 3500,
            'advance_paid' => 2000,
            'delivery_date' => now()->addDays(10)->toDateString(),
        ])->assertStatus(201)
            ->assertJsonPath('data.total', '7000.00')
            ->assertJsonPath('data.balance_due', '5000.00');

        $customId = $custom->json('data.id');
        $this->assertSame(38, $custom->json('data.measurements.chest'));

        // Remaining payment reduces the balance.
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/garments/custom-orders/{$customId}/payment", ['amount' => 5000])
            ->assertOk()->assertJsonPath('data.balance_due', '0.00');
        $this->assertDatabaseHas('garment_order_payments', ['order_type' => 'custom', 'order_id' => $customId, 'amount' => 5000]);

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/garments/custom-orders/{$customId}/status", ['status' => 'in_progress'])
            ->assertOk()->assertJsonPath('data.status', 'in_progress');

        // Alteration history.
        $alt = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/alterations', [
            'customer_name' => 'Fatima', 'garment_description' => 'Suit', 'alteration_type' => 'hem',
            'charges' => 800, 'due_date' => now()->addDays(2)->toDateString(),
        ])->assertStatus(201)->json('data');

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/garments/alterations/{$alt['id']}/status", ['status' => 'delivered'])
            ->assertOk()->assertJsonPath('data.status', 'delivered');
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/alterations')->assertOk()->assertJsonCount(1, 'data');

        // Tailoring order with fabric / style / design instructions + ledger payments.
        $fabric = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/fabrics', ['name' => 'Silk', 'unit' => 'meter', 'cost_per_unit' => 900])->json('data');
        $style = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/styles', ['name' => 'Suit'])->json('data');

        $order = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/tailoring', [
            'customer_name' => 'Fatima', 'fabric_id' => $fabric['id'], 'style_id' => $style['id'],
            'measurement_profile_id' => $profile['id'], 'design_instructions' => 'Bell sleeves',
            'quantity' => 1, 'charges' => 2500, 'advance_paid' => 500,
        ])->assertStatus(201)->assertJsonPath('data.balance_due', '2000.00')->json('data');

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/garments/tailoring/{$order['id']}/payment", ['amount' => 1500])
            ->assertOk()->assertJsonPath('data.balance_due', '500.00');
        $this->actingAs($admin, 'sanctum')->getJson("/api/v1/garments/tailoring/{$order['id']}/payments")
            ->assertOk()->assertJsonCount(2, 'data');
    }

    // ---- Fabric inventory ----------------------------------------------------

    public function test_fabric_inventory_stock_and_movements(): void
    {
        $admin = $this->admin();
        $fabric = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/fabrics', [
            'name' => 'Denim', 'unit' => 'meter', 'cost_per_unit' => 550,
        ])->json('data');

        $stock = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/fabric-stocks', [
            'fabric_id' => $fabric['id'], 'roll_number' => 'R-001', 'quantity' => 100, 'cost_per_unit' => 550,
        ])->assertStatus(201)->json('data');

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/garments/fabric-stocks/{$stock['id']}/movement", [
            'type' => 'issue', 'quantity' => 30, 'reference' => 'PROD-1',
        ])->assertStatus(201)->assertJsonPath('data.stock.quantity', '70.000');

        // Over-issue is refused.
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/garments/fabric-stocks/{$stock['id']}/movement", [
            'type' => 'issue', 'quantity' => 500,
        ])->assertStatus(422);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/fabric-stocks')
            ->assertOk()->assertJsonCount(1, 'data');
    }

    // ---- Production ----------------------------------------------------------

    public function test_production_completion_receives_finished_stock(): void
    {
        $admin = $this->admin();
        $product = $this->product();
        $variant = $this->variant($product, ['stock_quantity' => 0]);
        $product->adjustStock(0, 'restock', 'seed');

        $order = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/production-orders', [
            'product_id' => $product->id,
            'quantity_planned' => 10,
            'items' => [['variant_id' => $variant->id, 'size' => 'M', 'color' => 'Black', 'quantity' => 10]],
        ])->assertStatus(201)->json('data');

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/garments/production-orders/{$order['id']}/status", ['status' => 'sewing'])
            ->assertOk()->assertJsonPath('data.status', 'sewing');

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/garments/production-orders/{$order['id']}/status", ['status' => 'completed'])
            ->assertOk()->assertJsonPath('data.quantity_completed', 10);

        $this->assertSame(10, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(10, (int) $product->refresh()->stock_quantity);

        // Completing again must not double-add stock.
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/garments/production-orders/{$order['id']}/status", ['status' => 'completed']);
        $this->assertSame(10, (int) $variant->fresh()->stock_quantity);
    }

    // ---- Purchase planning ---------------------------------------------------

    public function test_purchase_plan_receive_adds_stock(): void
    {
        $admin = $this->admin();
        $product = $this->product();
        $variant = $this->variant($product, ['stock_quantity' => 2]);
        $product->adjustStock(2, 'restock', 'seed');

        $plan = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/purchase-plans', [
            'supplier_id' => $this->supplier()->id, 'season' => 'Winter',
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 8, 'expected_cost' => 300]],
        ])->assertStatus(201)->assertJsonPath('data.total_cost', '2400.00')->json('data');

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/garments/purchase-plans/{$plan['id']}/status", ['status' => 'received'])
            ->assertOk()->assertJsonPath('data.status', 'received');

        $this->assertSame(10, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(10, (int) $product->refresh()->stock_quantity);
        $this->assertDatabaseHas('garment_purchase_plan_items', ['plan_id' => $plan['id'], 'received_qty' => 8]);
    }

    // ---- Store transfers -----------------------------------------------------

    public function test_store_transfer_holds_receives_and_cancels_stock(): void
    {
        $admin = $this->admin();
        $from = Branch::create(['name' => 'Main', 'code' => 'BR-1']);
        $to = Branch::create(['name' => 'Mall', 'code' => 'BR-2']);
        $product = $this->product();
        $variant = $this->variant($product, ['stock_quantity' => 10]);
        $product->adjustStock(10, 'restock', 'seed');

        $transfer = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/transfers', [
            'from_branch_id' => $from->id, 'to_branch_id' => $to->id,
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 4]],
        ])->assertStatus(201)->assertJsonPath('data.status', 'in_transit')->json('data');

        // Held out of sellable stock while in transit.
        $this->assertSame(6, (int) $variant->fresh()->stock_quantity);
        $this->assertSame(6, (int) $product->refresh()->stock_quantity);

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/garments/transfers/{$transfer['id']}/receive")
            ->assertOk()->assertJsonPath('data.status', 'received');
        $this->assertSame(10, (int) $variant->fresh()->stock_quantity);

        // A second transfer cancelled restores the source.
        $t2 = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/transfers', [
            'from_branch_id' => $from->id, 'to_branch_id' => $to->id,
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 3]],
        ])->assertStatus(201)->json('data');
        $this->assertSame(7, (int) $variant->fresh()->stock_quantity);

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/garments/transfers/{$t2['id']}/cancel")
            ->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(10, (int) $variant->fresh()->stock_quantity);
    }

    // ---- Commissions ---------------------------------------------------------

    public function test_sale_creates_commission_record_and_can_be_paid(): void
    {
        $admin = $this->admin();
        $product = $this->product(['selling_price' => 1000]);
        $variant = $this->variant($product, ['price' => 1000, 'stock_quantity' => 5]);
        $product->adjustStock(5, 'restock', 'seed');

        $rule = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/commission-rules', [
            'staff_id' => $admin->id, 'rate_percent' => 5, 'flat_amount' => 50,
        ])->assertStatus(201)->json('data');

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $record = GarmentCommissionRecord::where('rule_id', $rule['id'])->first();
        $this->assertNotNull($record);
        // 5% of 1000 + 50 flat = 100.
        $this->assertSame(100.0, (float) $record->commission_amount);

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/garments/commission-records/{$record->id}/pay")
            ->assertOk()->assertJsonPath('data.status', 'paid');

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/commission-records')
            ->assertOk()->assertJsonPath('data.totals.commission_amount', 100);
    }

    // ---- Consignment ---------------------------------------------------------

    public function test_consignment_stock_sell_and_return(): void
    {
        $admin = $this->admin();
        $product = $this->product();
        $variant = $this->variant($product, ['stock_quantity' => 0]);
        $product->adjustStock(0, 'restock', 'seed');

        $consignment = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/consignment-stocks', [
            'consignor_name' => 'Local Tailor', 'product_id' => $product->id, 'variant_id' => $variant->id,
            'quantity_received' => 6, 'unit_cost' => 400, 'selling_price' => 700,
        ])->assertStatus(201)->json('data');

        $this->assertSame(6, (int) $variant->fresh()->stock_quantity);

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/garments/consignment-stocks/{$consignment['id']}/sell", ['quantity' => 2])
            ->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/garments/consignment-stocks/{$consignment['id']}/return", ['quantity' => 3])
            ->assertOk();

        $fresh = \App\Models\GarmentConsignmentStock::find($consignment['id']);
        $this->assertSame(2, (int) $fresh->quantity_sold);
        $this->assertSame(3, (int) $fresh->quantity_returned);
        $this->assertSame(1, $fresh->availableQuantity());
        $this->assertSame(1, (int) $variant->fresh()->stock_quantity);

        // Selling more than available is refused.
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/garments/consignment-stocks/{$consignment['id']}/sell", ['quantity' => 5])
            ->assertStatus(422);
    }

    // ---- Merchandising -------------------------------------------------------

    public function test_lookbook_bundle_and_loyalty_tier(): void
    {
        $admin = $this->admin();
        $product = $this->product(['name' => 'Kurta', 'selling_price' => 1500]);
        $variant = $this->variant($product, ['price' => 1500]);

        $lookbook = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/lookbooks', [
            'name' => 'Eid Edit', 'season' => 'Eid', 'status' => 'published',
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'notes' => 'Look 1']],
        ])->assertStatus(201)->json('data');
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/lookbooks')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($admin, 'sanctum')->getJson("/api/v1/garments/lookbooks/{$lookbook['id']}")
            ->assertOk()->assertJsonCount(1, 'data.items');

        $bundle = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/bundles', [
            'name' => 'Eid outfit', 'price' => 4200, 'discount_percent' => 10,
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 3]],
        ])->assertStatus(201)->json('data');
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/bundles')->assertOk()->assertJsonCount(1, 'data');
        $this->assertCount(1, \App\Models\GarmentOutfitBundle::find($bundle['id'])->items);

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/loyalty-tiers', [
            'name' => 'Gold', 'min_spend' => 5000, 'points_multiplier' => 2, 'discount_percent' => 5,
        ])->assertStatus(201);
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/loyalty-tiers')->assertOk()->assertJsonCount(1, 'data');
    }

    // ---- Reports -------------------------------------------------------------

    public function test_apparel_reports_return_expected_data(): void
    {
        $admin = $this->admin();
        $collection = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/collections', [
            'name' => 'Summer 26', 'season' => 'Summer', 'year' => 2026,
        ])->json('data');

        $product = $this->product(['name' => 'Kurta', 'season' => 'Summer', 'collection_id' => $collection['id']]);
        $variant = $this->variant($product, ['size' => 'M', 'color' => 'Black', 'price' => 600, 'purchase_price' => 300, 'stock_quantity' => 10]);
        $product->adjustStock(10, 'restock', 'seed');

        // A slow-moving variant (stock, no sales).
        $slow = $this->variant($product, ['name' => 'Pink / XL', 'size' => 'XL', 'color' => 'Pink', 'stock_quantity' => 7, 'purchase_price' => 300]);

        $branch = Branch::create(['name' => 'Main', 'code' => 'BR-R']);
        $admin->update(['branch_id' => $branch->id]);

        // Sale via POS (line_total 1200).
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        // Alteration revenue.
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/alterations', [
            'customer_name' => 'Ali', 'alteration_type' => 'sleeve', 'charges' => 700,
        ])->assertStatus(201);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/reports/size-performance')
            ->assertOk()->assertJsonPath('data.rows.0.size', 'M')->assertJsonPath('data.rows.0.qty', 2);
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/reports/colour-performance')
            ->assertOk()->assertJsonPath('data.rows.0.color', 'Black');
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/reports/collection-sales')
            ->assertOk()->assertJsonPath('data.rows.0.collection', 'Summer 26');
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/reports/seasonal-sales')
            ->assertOk()->assertJsonPath('data.rows.0.season', 'Summer');
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/reports/slow-moving-variants')
            ->assertOk()->assertJsonPath('data.rows.0.variant_id', $slow->id);
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/reports/stock-valuation')
            ->assertOk()->assertJsonStructure(['data' => ['total_value', 'rows']]);
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/reports/tailoring-orders')
            ->assertOk()->assertJsonStructure(['data' => ['totals', 'rows']]);
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/reports/alteration-revenue')
            ->assertOk()->assertJsonPath('data.totals.revenue', 700);
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/reports/product-profitability')
            ->assertOk()->assertJsonPath('data.rows.0.product', 'Kurta')
            ->assertJsonPath('data.rows.0.profit', 600);
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/garments/reports/branch-performance')
            ->assertOk()->assertJsonPath('data.rows.0.branch', 'Main');
    }

    // ---- Exchange price difference -------------------------------------------

    public function test_exchange_refunds_when_replacement_is_cheaper(): void
    {
        $admin = $this->admin();
        $product = $this->product(['selling_price' => 800]);
        $original = $this->variant($product, ['name' => 'Red / M', 'size' => 'M', 'color' => 'Red', 'price' => 800, 'stock_quantity' => 3]);
        $cheaper = $this->variant($product, ['name' => 'Red / S', 'size' => 'S', 'color' => 'Red', 'price' => 650, 'stock_quantity' => 4]);
        $product->adjustStock(7, 'restock', 'seed');

        $order = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'variant_id' => $original->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');
        $itemId = $order['items'][0]['id'];

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/exchanges', [
            'pos_order_item_id' => $itemId,
            'exchange_type' => 'exchange',
            'exchanged_with_variant_id' => $cheaper->id,
        ])->assertStatus(201)
            ->assertJsonPath('data.price_difference', '-150.00')
            ->assertJsonPath('data.refund_amount', '150.00')
            ->assertJsonPath('data.collected_amount', '0.00');

        // Original: 3 → sold to 2 → restocked to 3. Replacement: 4 → 3.
        $this->assertSame(3, (int) $original->fresh()->stock_quantity);
        $this->assertSame(3, (int) $cheaper->fresh()->stock_quantity);
    }
}
