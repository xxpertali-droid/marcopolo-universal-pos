<?php

namespace Tests\Feature;

use App\Models\BakeryLabourRate;
use App\Models\BakeryOverhead;
use App\Models\CakeOrder;
use App\Models\Category;
use App\Models\Oven;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductionBatch;
use App\Models\ProductionOrder;
use App\Models\Recipe;
use App\Models\RecipeIngredient;
use App\Models\Setting;
use App\Models\User;
use App\Services\ProductionEngineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Bakery production engine: the complete recipe -> order -> availability ->
 * reservation -> start -> stages -> consumption -> wastage -> completion ->
 * batch generation -> finished goods -> POS sale -> profitability workflow,
 * plus partial production, failed batches and duplicate-deduction protection.
 */
class BakeryProductionEngineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'bakery');
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Bakery Admin', 'email' => 'admin-bake-eng@example.com', 'phone' => '+10000004001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Bakery Cashier', 'email' => 'cashier-bake-eng@example.com', 'phone' => '+10000004002',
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

    private function recipe(Product $finished, array $ingredients, float $yield = 1, array $attrs = []): Recipe
    {
        $recipe = Recipe::create(array_merge([
            'product_id' => $finished->id,
            'name' => 'Recipe for '.$finished->name,
            'yield_qty' => $yield,
            'cost' => 0,
        ], $attrs));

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

    private function engine(): ProductionEngineService
    {
        return app(ProductionEngineService::class);
    }

    // ---- Full workflow -----------------------------------------------------

    public function test_full_production_workflow_deducts_stock_and_generates_batch(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Chocolate Cake', 'selling_price' => 800, 'stock_quantity' => 10, 'shelf_life_days' => 3]);
        $flour = $this->product(['name' => 'Flour', 'purchase_price' => 20, 'stock_quantity' => 100]);
        $sugar = $this->product(['name' => 'Sugar', 'purchase_price' => 10, 'stock_quantity' => 50]);
        $recipe = $this->recipe($cake, [
            ['product' => $flour, 'qty' => 2],
            ['product' => $sugar, 'qty' => 1],
        ], 1, ['labour_minutes' => 30, 'packaging_cost' => 5]);

        BakeryLabourRate::create(['name' => 'Baker', 'hourly_rate' => 200, 'business_type' => 'bakery']);
        BakeryOverhead::create(['name' => 'Electricity', 'basis' => 'per_unit', 'per_unit_amount' => 2, 'business_type' => 'bakery']);

        // 1. Recipe selection -> production order (3 cakes).
        $create = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/production-orders', [
                'recipe_id' => $recipe->id,
                'planned_qty' => 3,
            ])->assertStatus(201);

        $orderId = $create->json('data.id');
        $this->assertEquals(3.0, (float) $create->json('data.planned_qty'));
        $this->assertEquals('planned', $create->json('data.status'));
        $this->assertDatabaseCount('production_order_items', 2);

        // 2. Ingredient availability.
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/bakery/production-orders/{$orderId}/availability")
            ->assertOk()
            ->assertJsonPath('data.0.sufficient', true);

        // 3. Ingredient reservation.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/bakery/production-orders/{$orderId}/reserve")
            ->assertOk()
            ->assertJsonPath('data.status', 'reserved');
        $this->assertDatabaseCount('production_reservations', 2);
        $this->assertDatabaseHas('production_reservations', ['ingredient_product_id' => $flour->id, 'status' => 'reserved']);

        // 4. Production start.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/bakery/production-orders/{$orderId}/start")
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress');
        $this->assertDatabaseCount('production_stages', 4);

        // 5. Production stages (mixing -> baking -> cooling -> finishing).
        foreach (['mixing', 'baking', 'cooling', 'finishing'] as $stage) {
            $this->actingAs($admin, 'sanctum')
                ->postJson("/api/v1/bakery/production-orders/{$orderId}/stage", ['stage' => $stage])
                ->assertOk()
                ->assertJsonPath('data.stage.stage', $stage)
                ->assertJsonPath('data.stage.status', 'completed');
        }

        // 6. Actual ingredient consumption (defaults to required: 6 flour, 3 sugar).
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/bakery/production-orders/{$orderId}/consume")
            ->assertOk();

        // Flour 100 - 6 = 94, sugar 50 - 3 = 47.
        $this->assertDatabaseHas('products', ['id' => $flour->id, 'stock_quantity' => 94]);
        $this->assertDatabaseHas('products', ['id' => $sugar->id, 'stock_quantity' => 47]);

        // 7. Wastage recording (0.5 sugar wasted during production).
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/bakery/production-orders/{$orderId}/wastage", [
                'ingredient_product_id' => $sugar->id,
                'quantity' => 0.5,
                'reason' => 'spillage',
            ])->assertStatus(201);
        $this->assertDatabaseHas('products', ['id' => $sugar->id, 'stock_quantity' => 46.5]);

        // 8. Completion -> batch generation + finished goods.
        $complete = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/bakery/production-orders/{$orderId}/complete", [
                'actual_yield' => 3,
            ])->assertOk();

        $complete->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.actual_yield', 3)
            ->assertJsonPath('data.yield_percent', 100);

        // Cake stock 10 + 3 = 13; a production batch + a product lot exist.
        $this->assertDatabaseHas('products', ['id' => $cake->id, 'stock_quantity' => 13]);
        $this->assertDatabaseHas('production_batches', ['recipe_id' => $recipe->id, 'production_order_id' => $orderId]);
        $lot = ProductBatch::where('product_id', $cake->id)->first();
        $this->assertNotNull($lot);
        $this->assertEquals(3.0, (float) $lot->quantity);
        $this->assertNotNull($lot->expiry_date, 'shelf-life product must generate an expiry date');

        // Costing: ingredient = 6*20 + 3*10 = 150 + wastage 0.5*10 = 5 => 155.
        // Labour 30 min @ 200/h = 100; overhead 3*2 = 6; packaging 3*5 = 15.
        // Total = 155 + 100 + 6 + 15 = 276; cost/unit = 92.
        $order = ProductionOrder::findOrFail($orderId);
        $this->assertEqualsWithDelta(155.0, (float) $order->ingredient_cost, 0.01);
        $this->assertEqualsWithDelta(100.0, (float) $order->labour_cost, 0.01);
        $this->assertEqualsWithDelta(6.0, (float) $order->overhead_cost, 0.01);
        $this->assertEqualsWithDelta(15.0, (float) $order->packaging_cost, 0.01);
        $this->assertEqualsWithDelta(276.0, (float) $order->total_cost, 0.01);
        $this->assertEqualsWithDelta(92.0, (float) $order->cost_per_unit, 0.01);
        // Selling price 800 -> expected revenue 2400 -> gross profit 2124.
        $this->assertEqualsWithDelta(2124.0, (float) $order->gross_profit, 0.01);
        $this->assertDatabaseHas('bakery_production_costs', ['production_order_id' => $orderId]);

        // 9. POS availability: the finished product is now sellable.
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/orders', [
                'items' => [['product_id' => $cake->id, 'quantity' => 1]],
                'payment_method' => 'cash',
            ])->assertStatus(201);
        $this->assertDatabaseHas('products', ['id' => $cake->id, 'stock_quantity' => 12]);
    }

    public function test_production_requires_sufficient_ingredients_to_reserve(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Cake', 'stock_quantity' => 0]);
        $flour = $this->product(['name' => 'Flour', 'stock_quantity' => 1]);
        $recipe = $this->recipe($cake, [['product' => $flour, 'qty' => 2]]);

        $orderId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/production-orders', ['recipe_id' => $recipe->id, 'planned_qty' => 3])
            ->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/bakery/production-orders/{$orderId}/reserve")
            ->assertStatus(422);

        $this->assertDatabaseCount('production_reservations', 0);
    }

    public function test_duplicate_ingredient_consumption_is_prevented(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Cake', 'stock_quantity' => 0]);
        $flour = $this->product(['name' => 'Flour', 'stock_quantity' => 100]);
        $recipe = $this->recipe($cake, [['product' => $flour, 'qty' => 2]]);

        $orderId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/production-orders', ['recipe_id' => $recipe->id, 'planned_qty' => 3])
            ->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/bakery/production-orders/{$orderId}/start")->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/bakery/production-orders/{$orderId}/consume")->assertOk();

        // Second consume must be rejected and must NOT deduct again.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/bakery/production-orders/{$orderId}/consume")
            ->assertStatus(422);

        $this->assertDatabaseHas('products', ['id' => $flour->id, 'stock_quantity' => 94]);
    }

    public function test_partial_production_records_variance_and_partial_status(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Cake', 'stock_quantity' => 0]);
        $flour = $this->product(['name' => 'Flour', 'stock_quantity' => 100]);
        $recipe = $this->recipe($cake, [['product' => $flour, 'qty' => 2]]);

        $orderId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/production-orders', ['recipe_id' => $recipe->id, 'planned_qty' => 10])
            ->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/bakery/production-orders/{$orderId}/start")->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/bakery/production-orders/{$orderId}/consume")->assertOk();

        // Only 7 of 10 came out -> partially_completed, variance -3, yield 70%.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/bakery/production-orders/{$orderId}/complete", ['actual_yield' => 7])
            ->assertOk()
            ->assertJsonPath('data.status', 'partially_completed')
            ->assertJsonPath('data.actual_yield', 7)
            ->assertJsonPath('data.yield_percent', 70)
            ->assertJsonPath('data.variance_qty', -3);

        $this->assertDatabaseHas('products', ['id' => $cake->id, 'stock_quantity' => 7]);
        $this->assertDatabaseHas('production_batches', ['production_order_id' => $orderId, 'status' => 'partially_completed']);
    }

    public function test_failed_batch_adds_no_finished_goods(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Cake', 'stock_quantity' => 0]);
        $flour = $this->product(['name' => 'Flour', 'stock_quantity' => 100]);
        $recipe = $this->recipe($cake, [['product' => $flour, 'qty' => 2]]);

        $orderId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/production-orders', ['recipe_id' => $recipe->id, 'planned_qty' => 5])
            ->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/bakery/production-orders/{$orderId}/start")->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/bakery/production-orders/{$orderId}/consume")->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/bakery/production-orders/{$orderId}/complete", ['actual_yield' => 0])
            ->assertOk()
            ->assertJsonPath('data.status', 'failed');

        // No finished goods added; ingredients stay consumed (a recorded loss).
        $this->assertDatabaseHas('products', ['id' => $cake->id, 'stock_quantity' => 0]);
        $this->assertDatabaseCount('product_batches', 0);
    }

    public function test_marking_order_failed_releases_reservations(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Cake', 'stock_quantity' => 0]);
        $flour = $this->product(['name' => 'Flour', 'stock_quantity' => 100]);
        $recipe = $this->recipe($cake, [['product' => $flour, 'qty' => 2]]);

        $orderId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/production-orders', ['recipe_id' => $recipe->id, 'planned_qty' => 3])
            ->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/bakery/production-orders/{$orderId}/reserve")->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/bakery/production-orders/{$orderId}/fail", ['reason' => 'Oven failure'])
            ->assertOk()
            ->assertJsonPath('data.status', 'failed');

        $this->assertDatabaseHas('production_reservations', ['production_order_id' => $orderId, 'status' => 'released']);
        $this->assertDatabaseHas('products', ['id' => $flour->id, 'stock_quantity' => 100]);
    }

    public function test_ingredient_price_change_does_not_rewrite_historical_cost(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Cake', 'stock_quantity' => 0]);
        $flour = $this->product(['name' => 'Flour', 'purchase_price' => 20, 'stock_quantity' => 100]);
        $recipe = $this->recipe($cake, [['product' => $flour, 'qty' => 2]]);

        $orderId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/production-orders', ['recipe_id' => $recipe->id, 'planned_qty' => 3])
            ->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/bakery/production-orders/{$orderId}/start")->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/bakery/production-orders/{$orderId}/consume")->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/bakery/production-orders/{$orderId}/complete", ['actual_yield' => 3])
            ->assertOk();

        $before = (float) ProductionOrder::findOrFail($orderId)->ingredient_cost;
        $this->assertEqualsWithDelta(120.0, $before, 0.01); // 6 * 20

        // Flour price triples AFTER production.
        $flour->update(['purchase_price' => 60]);

        $after = (float) ProductionOrder::findOrFail($orderId)->ingredient_cost;
        $this->assertEqualsWithDelta(120.0, $after, 0.01, 'historical production cost must use the snapshot cost');

        // The snapshot on the consumption row is also preserved.
        $this->assertDatabaseHas('production_consumptions', [
            'production_order_id' => $orderId,
            'ingredient_product_id' => $flour->id,
            'unit_cost' => 20,
        ]);
    }

    // ---- Recipe versions ---------------------------------------------------

    public function test_recipe_versions_snapshot_and_activation(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Cake', 'stock_quantity' => 0]);
        $flour = $this->product(['name' => 'Flour', 'stock_quantity' => 100]);
        $sugar = $this->product(['name' => 'Sugar', 'stock_quantity' => 100]);
        $recipe = $this->recipe($cake, [['product' => $flour, 'qty' => 2]]);

        $v1 = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/recipes/{$recipe->id}/versions", [
                'notes' => 'Original',
                'make_current' => true,
                'ingredients' => [['product_id' => $flour->id, 'qty' => 2, 'unit' => 'kg']],
            ])->assertStatus(201)->json('data');

        $v2 = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/recipes/{$recipe->id}/versions", [
                'notes' => 'Extra sugar',
                'make_current' => true,
                'ingredients' => [
                    ['product_id' => $flour->id, 'qty' => 2, 'unit' => 'kg'],
                    ['product_id' => $sugar->id, 'qty' => 1, 'unit' => 'kg'],
                ],
            ])->assertStatus(201)->json('data');

        $this->assertSame(1, $v1['version_number']);
        $this->assertSame(2, $v2['version_number']);
        $this->assertSame($v2['id'], Recipe::findOrFail($recipe->id)->current_version_id);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/recipes/{$recipe->id}/versions")
            ->assertOk()
            ->assertJsonCount(2, 'data.versions');

        // A production order created now uses version 2's ingredients (2 + 1).
        $order = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/production-orders', ['recipe_id' => $recipe->id, 'planned_qty' => 1])
            ->assertStatus(201)->json('data');
        $this->assertSame(2, $order['recipe_version']);
        $this->assertCount(2, $order['items']);

        // Re-activate v1 and confirm the pointer moves.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/recipes/{$recipe->id}/versions/{$v1['id']}/activate")
            ->assertOk();
        $this->assertSame($v1['id'], Recipe::findOrFail($recipe->id)->current_version_id);
    }

    // ---- Cake order customisation + scheduling -----------------------------

    public function test_cake_order_customisation_fields_and_production_scheduling(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Custom Cake', 'stock_quantity' => 0]);
        $flour = $this->product(['name' => 'Flour', 'stock_quantity' => 100]);
        $recipe = $this->recipe($cake, [['product' => $flour, 'qty' => 2]]);

        $order = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/cake-orders', [
                'customer_name' => 'Ayesha',
                'flavour' => 'Chocolate',
                'size' => '2 lb',
                'filling' => 'Ganache',
                'toppings' => 'Fresh strawberries',
                'decoration_instructions' => 'Pink piping, name in gold',
                'weight_kg' => 1,
                'delivery_date' => now()->addDays(2)->toDateString(),
                'delivery_time' => '17:00',
                'total_price' => 5000,
            ])->assertStatus(201)
            ->assertJsonPath('data.size', '2 lb')
            ->assertJsonPath('data.filling', 'Ganache')
            ->assertJsonPath('data.toppings', 'Fresh strawberries')
            ->assertJsonPath('data.decoration_instructions', 'Pink piping, name in gold')
            ->json('data');

        // Schedule production for the cake order.
        $scheduled = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/cake-orders/{$order['id']}/schedule-production", [
                'recipe_id' => $recipe->id,
                'planned_qty' => 1,
            ])->assertStatus(201)->json('data');

        $productionOrderId = $scheduled['production_order']['id'];
        $this->assertDatabaseHas('cake_orders', ['id' => $order['id'], 'production_order_id' => $productionOrderId, 'status' => 'in_production']);

        // Completing production marks the cake order ready.
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/bakery/production-orders/{$productionOrderId}/start")->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/bakery/production-orders/{$productionOrderId}/consume")->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/bakery/production-orders/{$productionOrderId}/complete", ['actual_yield' => 1])
            ->assertOk();

        $this->assertSame('ready', CakeOrder::findOrFail($order['id'])->status);

        // Scheduling the same cake order twice is rejected.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/cake-orders/{$order['id']}/schedule-production", ['recipe_id' => $recipe->id])
            ->assertStatus(422);
    }

    // ---- Oven management ---------------------------------------------------

    public function test_oven_management_and_assignment(): void
    {
        $admin = $this->admin();

        $oven = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/ovens', [
                'name' => 'Deck Oven 1',
                'code' => 'OV-1',
                'capacity_units_per_hour' => 20,
                'min_temp_c' => 100,
                'max_temp_c' => 300,
            ])->assertStatus(201)->json('data');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/ovens')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Deck Oven 1');

        $cake = $this->product(['name' => 'Cake', 'stock_quantity' => 0]);
        $flour = $this->product(['name' => 'Flour', 'stock_quantity' => 100]);
        $recipe = $this->recipe($cake, [['product' => $flour, 'qty' => 1]]);

        $order = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/production-orders', [
                'recipe_id' => $recipe->id,
                'planned_qty' => 2,
                'oven_id' => $oven['id'],
                'scheduled_date' => now()->toDateString(),
            ])->assertStatus(201)->json('data');
        $this->assertSame($oven['id'], $order['oven']['id']);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/bakery/ovens/{$oven['id']}", ['capacity_units_per_hour' => 40])
            ->assertOk()
            ->assertJsonPath('data.capacity_units_per_hour', 40);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/bakery/ovens/{$oven['id']}")
            ->assertOk();
    }

    // ---- Substitution + overhead + labour ----------------------------------

    public function test_substitution_overhead_and_labour_config(): void
    {
        $admin = $this->admin();
        $butter = $this->product(['name' => 'Butter']);
        $margarine = $this->product(['name' => 'Margarine']);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/substitutions', [
                'ingredient_product_id' => $butter->id,
                'substitute_product_id' => $margarine->id,
                'conversion_ratio' => 1.2,
                'cost_impact_percent' => -10,
            ])->assertStatus(201);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/substitutions')
            ->assertOk()
            ->assertJsonPath('data.0.substitute_name', 'Margarine');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/overheads', ['name' => 'Rent', 'basis' => 'per_batch', 'amount_per_period' => 500])
            ->assertStatus(201);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/labour-rates', ['name' => 'Head Baker', 'hourly_rate' => 250])
            ->assertStatus(201);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/overheads')
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/labour-rates')
            ->assertOk()
            ->assertJsonPath('data.0.hourly_rate', 250);
    }

    // ---- Forecasting -------------------------------------------------------

    public function test_production_forecast_uses_sales_history(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Cake', 'selling_price' => 100, 'stock_quantity' => 100]);
        $flour = $this->product(['name' => 'Flour', 'stock_quantity' => 100]);
        $recipe = $this->recipe($cake, [['product' => $flour, 'qty' => 1]]);

        // Sell 14 units over the last 7 days -> avg 2/day.
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/orders', [
                'items' => [['product_id' => $cake->id, 'quantity' => 14]],
                'payment_method' => 'cash',
            ])->assertStatus(201);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/bakery/forecast?recipe_id={$recipe->id}&days=7")
            ->assertOk()
            ->assertJsonPath('data.qty_sold', 14)
            ->assertJsonPath('data.avg_daily', 2);
    }

    // ---- Reports -----------------------------------------------------------

    public function test_bakery_production_reports_return_real_data(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Cake', 'selling_price' => 200, 'stock_quantity' => 0]);
        $flour = $this->product(['name' => 'Flour', 'purchase_price' => 20, 'stock_quantity' => 100]);
        $recipe = $this->recipe($cake, [['product' => $flour, 'qty' => 2]]);

        $orderId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/production-orders', ['recipe_id' => $recipe->id, 'planned_qty' => 3])
            ->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/bakery/production-orders/{$orderId}/start")->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/bakery/production-orders/{$orderId}/consume")->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/bakery/production-orders/{$orderId}/complete", ['actual_yield' => 3])
            ->assertOk();

        // Sell 1 cake so revenue exists.
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/orders', [
                'items' => [['product_id' => $cake->id, 'quantity' => 1]],
                'payment_method' => 'cash',
            ])->assertStatus(201);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/reports/daily-production')
            ->assertOk()
            ->assertJsonPath('data.rows.0.produced_qty', 3);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/reports/production-cost')
            ->assertOk()
            ->assertJsonPath('data.totals.total_cost', 120); // 6 * 20

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/reports/ingredient-consumption')
            ->assertOk()
            ->assertJsonPath('data.rows.0.actual_qty', 6);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/reports/ingredient-stock')
            ->assertOk()
            ->assertJsonPath('data.rows.0.stock_quantity', 94);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/reports/batch-performance')
            ->assertOk()
            ->assertJsonPath('data.rows.0.status', 'completed');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/reports/cake-orders')
            ->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/reports/expiry-loss')
            ->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/reports/finished-goods')
            ->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/reports/profitability')
            ->assertOk()
            ->assertJsonPath('data.summary.revenue', 200)
            ->assertJsonPath('data.summary.production_cost', 120);
    }

    // ---- Backward compatibility + catalog metadata -------------------------

    public function test_legacy_productions_endpoint_still_works(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Legacy Cake', 'stock_quantity' => 0]);
        $flour = $this->product(['name' => 'Flour', 'stock_quantity' => 100]);
        $recipe = $this->recipe($cake, [['product' => $flour, 'qty' => 2]]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/bakery/productions', [
                'recipe_id' => $recipe->id,
                'qty_produced' => 4,
            ])->assertStatus(201);

        $this->assertDatabaseHas('products', ['id' => $cake->id, 'stock_quantity' => 4]);
        $this->assertDatabaseHas('products', ['id' => $flour->id, 'stock_quantity' => 92]);
        $this->assertDatabaseHas('production_batches', ['recipe_id' => $recipe->id, 'qty_produced' => 4]);
    }

    public function test_semi_finished_and_packaging_products_are_excluded_from_finished_goods(): void
    {
        $admin = $this->admin();
        $cake = $this->product(['name' => 'Finished Cake', 'stock_quantity' => 5]);
        $dough = $this->product(['name' => 'Croissant Dough', 'is_semi_finished' => true, 'production_stage' => 'mixing', 'stock_quantity' => 8]);
        $box = $this->product(['name' => 'Cake Box', 'is_packaging' => true, 'stock_quantity' => 50]);

        $rows = collect(
            $this->actingAs($admin, 'sanctum')
                ->getJson('/api/v1/bakery/reports/finished-goods')
                ->assertOk()
                ->json('data')
        );

        $ids = $rows->pluck('product_id')->all();
        $this->assertContains($cake->id, $ids);
        $this->assertNotContains($dough->id, $ids);
        $this->assertNotContains($box->id, $ids);

        // Seasonal metadata round-trips on the bakery catalog.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/products', [
                'category_id' => $cake->category_id,
                'name' => 'Winter Special',
                'sku' => 'WINTER-1',
                'purchase_price' => 50,
                'selling_price' => 120,
                'stock_quantity' => 10,
                'is_seasonal' => true,
                'season_name' => 'Winter',
            ])->assertStatus(201)
            ->assertJsonPath('data.is_seasonal', true)
            ->assertJsonPath('data.season_name', 'Winter');
    }

    // ---- Business-type isolation -------------------------------------------

    public function test_production_engine_is_isolated_to_bakery(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/production-orders')
            ->assertOk();

        Setting::set('business_type', 'restaurant');
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/bakery/production-orders')
            ->assertStatus(403);
    }
}
