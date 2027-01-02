<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CakeOrder;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\ProductionPlan;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Models\Setting;
use App\Models\User;
use App\Models\Wastage;
use App\Services\BakeryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Bakery vertical: daily production plans, custom cake orders + advance
 * payments, wastage tracking, same-day discount rules and the bakery reports.
 *
 * The controllers/migrations for these features already existed; this suite
 * locks in the ROUTES that were wired for them and the business rules they
 * enforce (ingredient deduction, balance recomputation, delivery gating,
 * end-of-day discount resolution, report aggregation).
 */
class BakeryModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'bakery');
    }

    // ---- Helpers -----------------------------------------------------------

    private function admin(): User
    {
        return User::create([
            'name' => 'Bakery Admin', 'email' => 'admin-bakery-mod@example.com', 'phone' => '+10000003001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Bakery Cashier', 'email' => 'cashier-bakery-mod@example.com', 'phone' => '+10000003002',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function product(array $attrs = []): Product
    {
        $category = Category::firstOrCreate(['name' => 'Bakery', 'slug' => 'bakery']);

        return Product::create(array_merge([
            'category_id' => $category->id,
            'name' => 'Product',
            'sku' => 'BAKE-'.uniqid(),
            'purchase_price' => 50,
            'selling_price' => 100,
            'stock_quantity' => 100,
            'low_stock_threshold' => 5,
            'is_active' => true,
            'business_type' => 'bakery',
        ], $attrs));
    }

    private function recipe(Product $finished, array $ingredients, float $yield = 1, float $manualCost = 0): Recipe
    {
        $recipe = Recipe::create([
            'product_id' => $finished->id,
            'name' => 'Recipe for '.$finished->name,
            'yield_qty' => $yield,
            'cost' => $manualCost,
        ]);

        foreach ($ingredients as $ing) {
            RecipeIngredient::create([
                'recipe_id' => $recipe->id,
                'ingredient_product_id' => $ing['product']->id,
                'qty' => $ing['qty'],
                'unit' => $ing['unit'] ?? 'kg',
            ]);
        }

        return $recipe;
    }

    private function paidOrder(User $cashier, array $items, array $overrides = []): PosOrder
    {
        $order = PosOrder::create(array_merge([
            'order_number' => 'POS-BK-'.uniqid(),
            'user_id' => $cashier->id,
            'subtotal' => 0, 'tax' => 0, 'discount_amount' => 0,
            'total' => 0, 'paid_amount' => 0, 'credit_amount' => 0,
            'payment_method' => 'cash', 'currency' => 'PKR', 'status' => 'paid',
        ], $overrides));

        foreach ($items as $it) {
            $qty = $it['qty'] ?? 1;
            $price = $it['price'] ?? (float) $it['product']->selling_price;
            PosOrderItem::create([
                'pos_order_id' => $order->id,
                'product_id' => $it['product']->id,
                'product_name' => $it['product']->name,
                'unit_price' => $price,
                'quantity' => $qty,
                'line_total' => round($price * $qty, 2),
            ]);
        }
        $order->update([
            'subtotal' => (float) $order->items()->sum('line_total'),
            'total' => (float) $order->items()->sum('line_total'),
            'paid_amount' => (float) $order->items()->sum('line_total'),
        ]);

        return $order;
    }

    // ---- 1. Daily production plans ----------------------------------------

    public function test_admin_creates_and_runs_daily_production_plan(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Cake', 'stock_quantity' => 10]);
        $flour = $this->product(['name' => 'Flour', 'stock_quantity' => 100, 'purchase_price' => 20]);
        $sugar = $this->product(['name' => 'Sugar', 'stock_quantity' => 50, 'purchase_price' => 10]);
        $recipe = $this->recipe($cake, [
            ['product' => $flour, 'qty' => 2],
            ['product' => $sugar, 'qty' => 1],
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/plans', [
                'plan_date' => now()->toDateString(),
                'notes' => 'Daily bake',
                'items' => [
                    ['recipe_id' => $recipe->id, 'planned_qty' => 3],
                ],
            ]);

        $response->assertStatus(201)->assertJsonPath('data.status', 'draft');
        $planId = $response->json('data.id');

        // Run the plan: 3 cakes -> cake stock 10+3=13; flour 2*3=6 -> 94; sugar 1*3=3 -> 47.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/bakery/plans/{$planId}/run")
            ->assertStatus(200)
            ->assertJsonPath('data.plan.status', 'completed');

        $this->assertDatabaseHas('products', ['id' => $cake->id, 'stock_quantity' => 13]);
        $this->assertDatabaseHas('products', ['id' => $flour->id, 'stock_quantity' => 94]);
        $this->assertDatabaseHas('products', ['id' => $sugar->id, 'stock_quantity' => 47]);
        $this->assertDatabaseHas('production_batches', ['recipe_id' => $recipe->id, 'qty_produced' => 3]);
        $this->assertDatabaseHas('production_plans', ['id' => $planId, 'status' => 'completed']);
    }

    public function test_plan_requires_at_least_one_item(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/bakery/plans', ['plan_date' => now()->toDateString(), 'items' => []])
            ->assertStatus(422);
    }

    public function test_completed_plan_cannot_be_deleted(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Cake', 'stock_quantity' => 10]);
        $recipe = $this->recipe($cake, [['product' => $this->product(['name' => 'Flour', 'stock_quantity' => 50]), 'qty' => 1]]);

        $plan = ProductionPlan::create([
            'plan_date' => now()->toDateString(), 'status' => 'completed', 'business_type' => 'bakery', 'created_by' => $admin->id,
        ]);
        $plan->items()->create(['recipe_id' => $recipe->id, 'planned_qty' => 1, 'produced_qty' => 1]);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/bakery/plans/{$plan->id}")
            ->assertStatus(422);
    }

    // ---- 2 & 3. Custom cake orders + advance/final payments ----------------

    public function test_create_cake_order_computes_balance(): void
    {
        $response = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/cake-orders', [
                'customer_name' => 'Ayesha Khan',
                'customer_phone' => '+923001234567',
                'flavour' => 'Chocolate',
                'weight_kg' => 2,
                'design_notes' => 'Two-tier with flowers',
                'cake_message' => 'Happy Birthday!',
                'fulfilment' => 'delivery',
                'delivery_date' => now()->addDays(2)->toDateString(),
                'delivery_time' => '18:00',
                'delivery_address' => 'DHA Phase 5, Lahore',
                'total_price' => 5000,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.status', 'new')
            ->assertJsonPath('data.balance_due', '5000.00')
            ->assertJsonPath('data.advance_paid', '0.00');

        $this->assertDatabaseHas('cake_orders', ['order_number' => $response->json('data.order_number')]);
    }

    public function test_advance_and_final_payments_track_balance(): void
    {
        $admin = $this->admin();
        $order = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/cake-orders', [
                'customer_name' => 'Bilal', 'flavour' => 'Vanilla', 'delivery_date' => now()->addDays(3)->toDateString(),
                'total_price' => 5000,
            ])->json('data.id');

        // Advance 2000 -> balance 3000.
        $afterAdvance = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/cake-orders/{$order}/payments", ['type' => 'advance', 'amount' => 2000, 'payment_method' => 'cash'])
            ->assertStatus(200)
            ->assertJsonPath('data.advance_paid', '2000.00')
            ->assertJsonPath('data.balance_due', '3000.00');

        // Final 3000 -> balance 0.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/cake-orders/{$order}/payments", ['type' => 'final', 'amount' => 3000])
            ->assertStatus(200)
            ->assertJsonPath('data.advance_paid', '5000.00')
            ->assertJsonPath('data.balance_due', '0.00');

        $this->assertDatabaseCount('cake_order_payments', 2);
        $this->assertDatabaseHas('cake_order_payments', ['cake_order_id' => $order, 'type' => 'advance', 'amount' => 2000]);
        $this->assertDatabaseHas('cake_order_payments', ['cake_order_id' => $order, 'type' => 'final', 'amount' => 3000]);
    }

    public function test_final_payment_cannot_exceed_balance(): void
    {
        $admin = $this->admin();
        $order = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/cake-orders', [
                'customer_name' => 'Sara', 'flavour' => 'Red Velvet', 'delivery_date' => now()->addDays(1)->toDateString(),
                'total_price' => 5000,
            ])->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/cake-orders/{$order}/payments", ['type' => 'advance', 'amount' => 2000]);

        // 4000 final > 3000 balance -> 422.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/cake-orders/{$order}/payments", ['type' => 'final', 'amount' => 4000])
            ->assertStatus(422);
    }

    public function test_cannot_mark_delivered_with_balance_owed(): void
    {
        $admin = $this->admin();
        $order = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/cake-orders', [
                'customer_name' => 'Omar', 'flavour' => 'Black Forest', 'delivery_date' => now()->addDays(1)->toDateString(),
                'total_price' => 8000,
            ])->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/cake-orders/{$order}/status", ['status' => 'delivered'])
            ->assertStatus(422);
    }

    public function test_order_status_lifecycle_and_print_slip(): void
    {
        $admin = $this->admin();
        $order = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/cake-orders', [
                'customer_name' => 'Hira', 'flavour' => 'Pineapple', 'delivery_date' => now()->addDays(1)->toDateString(),
                'total_price' => 3000,
            ])->json('data.id');

        // Settle in full first (advance + final), then walk the status lifecycle.
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/cake-orders/{$order}/payments", ['type' => 'advance', 'amount' => 1200]);
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/cake-orders/{$order}/payments", ['type' => 'final', 'amount' => 1800]);

        foreach (['in_production', 'ready', 'delivered'] as $status) {
            $this->actingAs($admin, 'sanctum')
                ->patchJson("/api/v1/cake-orders/{$order}/status", ['status' => $status])
                ->assertStatus(200)
                ->assertJsonPath('data.status', $status);
        }

        // The order slip carries the full detail + payment history.
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/cake-orders/{$order}/print-slip")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'delivered')
            ->assertJsonPath('data.balance_due', '0.00')
            ->assertJsonPath('data.payments.0.amount', '1200.00');
    }

    public function test_cake_order_requires_delivery_date(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/cake-orders', ['customer_name' => 'No Date', 'flavour' => 'Sponge'])
            ->assertStatus(422);
    }

    // ---- 4. Daily fresh-stock wastage -------------------------------------

    public function test_record_wastage_deducts_stock_and_values(): void
    {
        $admin = $this->admin();
        $bread = $this->product(['name' => 'Bread', 'purchase_price' => 40, 'selling_price' => 80, 'stock_quantity' => 20]);

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/wastages', [
                'product_id' => $bread->id,
                'quantity' => 5,
                'reason' => 'unsold',
                'notes' => 'End of day',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.quantity', '5.000')
            ->assertJsonPath('data.value', '200.00');

        // Stock 20-5=15; the write-off is audited as a `wastage` adjustment.
        $this->assertDatabaseHas('products', ['id' => $bread->id, 'stock_quantity' => 15]);
        $this->assertDatabaseHas('stock_adjustments', ['product_id' => $bread->id, 'type' => 'wastage', 'quantity_change' => -5]);
        $this->assertDatabaseHas('wastages', ['product_id' => $bread->id, 'quantity' => 5, 'value' => 200]);
    }

    public function test_wastage_refuses_insufficient_stock(): void
    {
        $admin = $this->admin();
        $bread = $this->product(['name' => 'Bread', 'stock_quantity' => 3]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/wastages', ['product_id' => $bread->id, 'quantity' => 5, 'reason' => 'spoiled'])
            ->assertStatus(422);
    }

    public function test_wastage_report_totals_and_groups_by_reason(): void
    {
        $admin = $this->admin();
        $bread = $this->product(['name' => 'Bread', 'purchase_price' => 40, 'stock_quantity' => 100]);
        $cake = $this->product(['name' => 'Cake', 'purchase_price' => 300, 'stock_quantity' => 50]);

        foreach ([[$bread, 4, 'unsold'], [$cake, 2, 'unsold'], [$bread, 1, 'spoiled']] as [$p, $q, $reason]) {
            Wastage::create([
                'product_id' => $p->id, 'quantity' => $q, 'reason' => $reason,
                'value' => round((float) $p->purchase_price * $q, 2),
                'entry_date' => now()->toDateString(), 'business_type' => 'bakery', 'entered_by' => $admin->id,
            ]);
        }

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/reports/wastage')
            ->assertStatus(200);

        $data = $response->json('data');
        // 4*40 + 2*300 + 1*40 = 160 + 600 + 40 = 800.
        $this->assertEquals(800.0, (float) $data['totals']['value']);
        $this->assertEquals(7.0, (float) $data['totals']['quantity']);

        $byReason = collect($data['by_reason'])->keyBy('reason');
        $this->assertEquals(760.0, (float) $byReason['unsold']['value']);
        $this->assertEquals(40.0, (float) $byReason['spoiled']['value']);
    }

    // ---- 5. Same-day expiry / discount rules ------------------------------

    public function test_discount_rule_effective_price_depends_on_time(): void
    {
        $product = $this->product(['name' => 'Bread', 'selling_price' => 100, 'stock_quantity' => 50]);
        \App\Models\BakeryDiscountRule::create([
            'product_id' => $product->id,
            'discount_percent' => 20,
            'applies_after_time' => '18:00',
            'is_auto' => true,
            'business_type' => 'bakery',
        ]);

        $service = app(BakeryService::class);

        // Before 6 PM -> full price.
        $this->assertFalse($service->effectivePrice($product, '10:00:00')['discounted']);
        $this->assertEquals(100.0, $service->effectivePrice($product, '10:00:00')['price']);

        // After 6 PM -> 20% off.
        $after = $service->effectivePrice($product, '19:00:00');
        $this->assertTrue($after['discounted']);
        $this->assertEquals(80.0, $after['price']);
        $this->assertEquals(20.0, $after['discount_percent']);
    }

    public function test_product_specific_rule_overrides_global_rule(): void
    {
        $product = $this->product(['name' => 'Bread', 'selling_price' => 100, 'stock_quantity' => 50]);
        \App\Models\BakeryDiscountRule::create([
            'product_id' => null, 'discount_percent' => 10, 'applies_after_time' => '00:00', 'business_type' => 'bakery',
        ]);
        \App\Models\BakeryDiscountRule::create([
            'product_id' => $product->id, 'discount_percent' => 25, 'applies_after_time' => '00:00', 'business_type' => 'bakery',
        ]);

        $price = app(BakeryService::class)->effectivePrice($product, '15:00:00');

        // The product-specific 25% wins over the catch-all 10%.
        $this->assertEquals(25.0, $price['discount_percent']);
        $this->assertEquals(75.0, $price['price']);
    }

    public function test_discount_rule_endpoint_applies_current_discount(): void
    {
        $admin = $this->admin();
        $bread = $this->product(['name' => 'Bread', 'selling_price' => 100, 'stock_quantity' => 50]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/discount-rules', [
                'product_id' => $bread->id,
                'discount_percent' => 20,
                'applies_after_time' => '00:00', // always in force
                'is_auto' => true,
            ])->assertStatus(201);

        // discount_percent is a whole float that JSON encodes as an integer (20).
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/bakery/effective-price/{$bread->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.discounted', true)
            ->assertJsonPath('data.discount_percent', 20)
            ->assertJsonPath('data.price', 80);
    }

    public function test_discount_rule_validates_percent_range(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/bakery/discount-rules', [
                'discount_percent' => 150, 'applies_after_time' => '18:00',
            ])->assertStatus(422);
    }

    public function test_sale_bills_the_in_force_discount_rule_price(): void
    {
        $cashier = $this->cashier();
        $bread = $this->product(['name' => 'Bread', 'selling_price' => 100, 'stock_quantity' => 50]);
        \App\Models\BakeryDiscountRule::create([
            'product_id' => $bread->id,
            'discount_percent' => 20,
            'applies_after_time' => '00:00', // always in force
            'is_auto' => true,
            'business_type' => 'bakery',
        ]);

        $response = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/orders', [
                'items' => [['product_id' => $bread->id, 'quantity' => 2]],
                'payment_method' => 'cash',
            ])->assertStatus(201);

        $order = PosOrder::find($response->json('data.id'));
        $this->assertNotNull($order);
        // 2 x 80 (20% off 100) = 160 subtotal; the rule is applied at billing.
        $this->assertEquals(160.0, (float) $order->subtotal);
        $item = $order->items()->first();
        $this->assertNotNull($item);
        $this->assertEquals(80.0, (float) $item->unit_price);
        $this->assertEquals(160.0, (float) $item->line_total);
    }

    public function test_sale_without_rule_uses_full_price(): void
    {
        $cashier = $this->cashier();
        $bread = $this->product(['name' => 'Bread', 'selling_price' => 100, 'stock_quantity' => 50]);

        $response = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/orders', [
                'items' => [['product_id' => $bread->id, 'quantity' => 1]],
                'payment_method' => 'cash',
            ])->assertStatus(201);

        $item = PosOrder::find($response->json('data.id'))->items()->first();
        $this->assertEquals(100.0, (float) $item->unit_price);
        $this->assertEquals(100.0, (float) $item->line_total);
    }

    public function test_bakery_dashboard_reports_wastage_today_without_sql_error(): void
    {
        $admin = $this->admin();
        $bread = $this->product(['name' => 'Bread', 'purchase_price' => 40, 'stock_quantity' => 20]);

        // Record today's wastage (uses the real `entry_date` column).
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/wastages', [
                'product_id' => $bread->id,
                'quantity' => 2,
                'reason' => 'unsold',
            ])->assertStatus(201);

        // The bakery dashboard must not crash with "Unknown column 'date'".
        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/stats')
            ->assertOk();

        $this->assertSame(1, (int) $response->json('data.vertical.wastage_today'));
    }

    // ---- 6. Bakery reports ------------------------------------------------

    public function test_recipe_cost_report_shows_unit_cost_and_margin(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Cake', 'selling_price' => 200, 'stock_quantity' => 10]);
        $flour = $this->product(['name' => 'Flour', 'purchase_price' => 40, 'stock_quantity' => 100]);
        $this->recipe($cake, [['product' => $flour, 'qty' => 2]], 1, 0); // unit cost = 2 * 40 = 80

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/reports/recipe-cost')
            ->assertStatus(200);

        $row = collect($response->json('data.recipes'))->firstWhere('product_id', $cake->id);
        $this->assertNotNull($row);
        $this->assertEquals(80.0, (float) $row['unit_cost']);
        $this->assertEquals(200.0, (float) $row['selling_price']);
        $this->assertEquals(120.0, (float) $row['gross_margin']);
        $this->assertEquals(60.0, (float) $row['margin_percent']);
    }

    public function test_order_calendar_groups_by_delivery_date(): void
    {
        $admin = $this->admin();
        $today = now()->toDateString();
        $tomorrow = now()->addDay()->toDateString();

        CakeOrder::create(['order_number' => 'CK-1', 'customer_name' => 'A', 'flavour' => 'Vanilla', 'delivery_date' => $today, 'total_price' => 1000, 'status' => 'new', 'business_type' => 'bakery', 'created_by' => $admin->id]);
        CakeOrder::create(['order_number' => 'CK-2', 'customer_name' => 'B', 'flavour' => 'Chocolate', 'delivery_date' => $today, 'total_price' => 2000, 'status' => 'in_production', 'business_type' => 'bakery', 'created_by' => $admin->id]);
        CakeOrder::create(['order_number' => 'CK-3', 'customer_name' => 'C', 'flavour' => 'Red Velvet', 'delivery_date' => $tomorrow, 'total_price' => 1500, 'status' => 'ready', 'business_type' => 'bakery', 'created_by' => $admin->id]);

        // Pass an explicit range so both dates fall inside it (the default `to`
        // is now()->endOfDay(), which would exclude a tomorrow-dated order).
        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/reports/order-calendar?from='.now()->subDays(1)->toDateString().'&to='.now()->addDays(2)->toDateString())
            ->assertStatus(200);

        $data = $response->json('data');
        $this->assertEquals(3, $data['summary']['total']);
        $this->assertEquals(1, $data['summary']['new']);
        $this->assertEquals(1, $data['summary']['in_production']);
        $this->assertEquals(1, $data['summary']['ready']);

        $days = collect($data['days'])->keyBy('date');
        $this->assertEquals(2, $days[$today]['count']);
        $this->assertEquals(1, $days[$tomorrow]['count']);
    }

    public function test_production_vs_sales_report(): void
    {
        $admin = $this->admin();
        $cashier = $this->cashier();
        $cake = $this->product(['name' => 'Cake', 'selling_price' => 100, 'stock_quantity' => 10]);
        $flour = $this->product(['name' => 'Flour', 'purchase_price' => 40, 'stock_quantity' => 100]);
        $recipe = $this->recipe($cake, [['product' => $flour, 'qty' => 2]]);

        // Produce 3 (unit cost 80 -> production cost 240), then sell 2 for 100 each.
        app(BakeryService::class)->produce($recipe, 3, (int) $admin->id, null);
        $this->paidOrder($cashier, [['product' => $cake, 'qty' => 2]]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/reports/production-vs-sales')
            ->assertStatus(200);

        $row = collect($response->json('data.rows'))->firstWhere('product_id', $cake->id);
        $this->assertNotNull($row);
        $this->assertEquals(3, (float) $row['qty_produced']);
        $this->assertEquals(2, (float) $row['qty_sold']);
        $this->assertEquals(240.0, (float) $row['production_cost']);
        $this->assertEquals(200.0, (float) $row['revenue']);
        $this->assertEquals(-40.0, (float) $row['gross_margin']);
    }

    // ---- 7. Module availability: bakery routes are isolated ----------------
    // The platform is ISOLATED (see BusinessType::modules()): a vertical activates
    // ONLY its own modules, so bakery routes are reachable for the bakery vertical
    // and rejected (403) for any other active business type.

    public function test_cake_orders_available_across_business_types(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/cake-orders')
            ->assertOk();

        Setting::set('business_type', 'restaurant');
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/cake-orders')
            ->assertStatus(403);
    }

    public function test_batch_production_passes_gate_for_non_bakery(): void
    {
        $admin = $this->admin();

        // For the bakery vertical the empty-items payload is rejected by
        // VALIDATION (422); for a foreign vertical the MODULE gate (403) fires first.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/plans', ['plan_date' => now()->toDateString(), 'items' => []])
            ->assertStatus(422);

        Setting::set('business_type', 'restaurant');
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/plans', ['plan_date' => now()->toDateString(), 'items' => []])
            ->assertStatus(403);
    }

    public function test_wastage_available_across_business_types(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/wastages')
            ->assertOk();

        // `wastage` is enabled for BOTH bakery (fresh-stock write-offs) and
        // restaurant (kitchen food waste), so a restaurant is allowed. It is
        // NOT enabled for a vertical without a kitchen, e.g. hotel — the
        // isolation gate still blocks that.
        Setting::set('business_type', 'restaurant');
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/wastages')
            ->assertOk();

        Setting::set('business_type', 'hotel');
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/wastages')
            ->assertStatus(403);
    }

    public function test_discount_rules_available_across_business_types(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/discount-rules')
            ->assertOk();

        Setting::set('business_type', 'restaurant');
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/discount-rules')
            ->assertStatus(403);
    }

    public function test_bakery_reports_available_across_business_types(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/reports/order-calendar')
            ->assertOk();

        Setting::set('business_type', 'grocery');
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/reports/order-calendar')
            ->assertStatus(403);
    }
}
