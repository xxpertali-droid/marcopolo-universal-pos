<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Deal;
use App\Models\KitchenTicket;
use App\Models\ModifierGroup;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\RestaurantTable;
use App\Models\Rider;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RestaurantModuleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The restaurant vertical must be active so the module-gated routes pass.
        Setting::set('business_type', 'restaurant');
        // Clean math for total assertions (tax disabled for the module tests).
        Setting::set('tax_rate', '0');
    }

    private ?User $adminUser = null;
    private ?User $cashierUser = null;
    private ?User $waiterUser = null;

    private function admin(): User
    {
        return $this->adminUser ??= User::create([
            'name' => 'Admin', 'email' => 'admin-rm@example.com', 'phone' => '+10000003001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return $this->cashierUser ??= User::create([
            'name' => 'Cashier', 'email' => 'cashier-rm@example.com', 'phone' => '+10000003002',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function waiter(): User
    {
        return $this->waiterUser ??= User::create([
            'name' => 'Waiter', 'email' => 'waiter-rm@example.com', 'phone' => '+10000003003',
            'password' => Hash::make('password'), 'role' => 'staff', 'status' => 'active',
        ]);
    }

    private function product(array $attrs = []): Product
    {
        $category = Category::firstOrCreate(['name' => 'Food', 'slug' => 'food-rm']);

        return Product::create(array_merge([
            'category_id' => $category->id,
            'name' => 'Biryani',
            'sku' => 'BRY-'.uniqid(),
            'purchase_price' => 40,
            'selling_price' => 100,
            'stock_quantity' => 50,
            'low_stock_threshold' => 1,
            'is_active' => true,
        ], $attrs));
    }

    private function table(array $attrs = []): RestaurantTable
    {
        return RestaurantTable::create(array_merge([
            'name' => 'T'.rand(10, 99),
            'code' => 'T'.uniqid(),
            'capacity' => 4,
            'status' => 'available',
            'floor' => 'Ground',
            'is_active' => true,
        ], $attrs));
    }

    private function makeOrder(User $cashier, array $overrides = []): PosOrder
    {
        return PosOrder::create(array_merge([
            'order_number' => 'POS-RM-'.uniqid(),
            'user_id' => $cashier->id,
            'subtotal' => 100, 'tax' => 0, 'discount_amount' => 0,
            'total' => 100, 'paid_amount' => 100, 'credit_amount' => 0,
            'payment_method' => 'cash', 'currency' => 'PKR', 'status' => 'paid',
            'order_type' => 'dine_in',
        ], $overrides));
    }

    private function addItem(PosOrder $order, Product $product, float $qty = 1, float $price = null): PosOrderItem
    {
        $price = $price ?? (float) $product->selling_price;

        return PosOrderItem::create([
            'pos_order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'unit_price' => $price,
            'quantity' => $qty,
            'line_total' => round($price * $qty, 2),
        ]);
    }

    // ---- Table layout / status ---------------------------------------------

    public function test_floor_layout_groups_tables_and_counts_status(): void
    {
        $this->table(['name' => 'T1', 'status' => 'occupied', 'floor' => 'Ground', 'section' => 'Window']);
        $this->table(['name' => 'T2', 'status' => 'available', 'floor' => 'Ground', 'section' => 'Window']);
        $this->table(['name' => 'T3', 'status' => 'reserved', 'floor' => 'First', 'section' => null]);

        $res = $this->actingAs($this->cashier(), 'sanctum')
            ->getJson('/api/v1/restaurant/layout')
            ->assertOk()
            ->assertJsonPath('data.summary.total', 3)
            ->assertJsonPath('data.summary.occupied', 1)
            ->assertJsonPath('data.summary.available', 1)
            ->assertJsonPath('data.summary.reserved', 1);

        $floors = $res->json('data.floors');
        $this->assertArrayHasKey('Ground', $floors);
        $this->assertArrayHasKey('First', $floors);
    }

    public function test_seat_order_marks_table_occupied(): void
    {
        $table = $this->table(['status' => 'available']);
        $order = $this->makeOrder($this->cashier());

        $this->actingAs($this->cashier(), 'sanctum')
            ->patchJson("/api/v1/restaurant/tables/{$table->id}/seat", ['order_id' => $order->id])
            ->assertOk()
            ->assertJsonPath('data.status', 'occupied');

        $this->assertDatabaseHas('pos_orders', ['id' => $order->id, 'restaurant_table_id' => $table->id, 'order_type' => 'dine_in']);
    }

    public function test_free_table_requires_no_pending_order(): void
    {
        $table = $this->table(['status' => 'occupied']);
        // A pending order is still open at the table -> cannot free.
        $this->makeOrder($this->cashier(), ['restaurant_table_id' => $table->id, 'status' => 'pending']);

        $this->actingAs($this->cashier(), 'sanctum')
            ->patchJson("/api/v1/restaurant/tables/{$table->id}/free")
            ->assertStatus(422);
    }

    public function test_bill_printed_status(): void
    {
        $table = $this->table(['status' => 'occupied']);

        $this->actingAs($this->cashier(), 'sanctum')
            ->patchJson("/api/v1/restaurant/tables/{$table->id}/bill-printed")
            ->assertOk()
            ->assertJsonPath('data.status', 'bill_printed');
    }

    // ---- KOT ----------------------------------------------------------------

    public function test_kot_generation_prints_order_lines(): void
    {
        $order = $this->makeOrder($this->cashier());
        $this->addItem($order, $this->product(['name' => 'Biryani']));

        $res = $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/kitchen/orders/{$order->id}/kot")
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.items.0.product_name', 'Biryani');

        $this->assertDatabaseHas('kitchen_tickets', ['pos_order_id' => $order->id, 'status' => 'pending']);
        $this->assertDatabaseHas('kitchen_ticket_items', ['kitchen_ticket_id' => $res->json('data.id')]);
    }

    public function test_kot_reprint_bumps_counter(): void
    {
        $order = $this->makeOrder($this->cashier());
        $this->addItem($order, $this->product());

        $ticketId = $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/kitchen/orders/{$order->id}/kot")
            ->json('data.id');

        $this->actingAs($this->cashier(), 'sanctum')
            ->patchJson("/api/v1/kitchen/kots/{$ticketId}/reprint")
            ->assertOk()
            ->assertJsonPath('data.reprinted_count', 1);

        $this->assertDatabaseHas('kitchen_tickets', ['id' => $ticketId, 'reprinted_count' => 1]);
    }

    public function test_generate_kot_twice_refuses_duplicate_ticket(): void
    {
        $order = $this->makeOrder($this->cashier());
        $this->addItem($order, $this->product());

        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/kitchen/orders/{$order->id}/kot")
            ->assertStatus(201);

        // The same items are already on a ticket -> no duplicate ticket.
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/kitchen/orders/{$order->id}/kot")
            ->assertStatus(422);

        $this->assertSame(1, KitchenTicket::where('pos_order_id', $order->id)->count());
    }

    public function test_kot_status_advances_lines(): void
    {
        $order = $this->makeOrder($this->cashier());
        $item = $this->addItem($order, $this->product());

        $ticketId = $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/kitchen/orders/{$order->id}/kot")
            ->json('data.id');

        $this->actingAs($this->cashier(), 'sanctum')
            ->patchJson("/api/v1/kitchen/kots/{$ticketId}/status", ['status' => 'ready'])
            ->assertOk()
            ->assertJsonPath('data.status', 'ready');

        $this->assertDatabaseHas('pos_order_items', ['id' => $item->id, 'kot_status' => 'ready']);
    }

    public function test_item_cancellation_requires_reason_and_marks_cancelled(): void
    {
        $order = $this->makeOrder($this->cashier());
        $item = $this->addItem($order, $this->product());

        // A cashier lacks the manager permission required to cancel a sent item.
        $this->actingAs($this->cashier(), 'sanctum')
            ->patchJson("/api/v1/kitchen/orders/{$order->id}/items/{$item->id}/cancel", ['reason' => 'Out of stock'])
            ->assertStatus(403);

        // Missing reason -> 422 (manager-grade user).
        $this->actingAs($this->admin(), 'sanctum')
            ->patchJson("/api/v1/kitchen/orders/{$order->id}/items/{$item->id}/cancel", [])
            ->assertStatus(422);

        $this->actingAs($this->admin(), 'sanctum')
            ->patchJson("/api/v1/kitchen/orders/{$order->id}/items/{$item->id}/cancel", ['reason' => 'Out of stock'])
            ->assertOk();

        $this->assertDatabaseHas('pos_order_items', [
            'id' => $item->id, 'is_cancelled' => 1, 'cancellation_reason' => 'Out of stock',
        ]);
    }

    // ---- Modifiers ----------------------------------------------------------

    private function makeModifierGroup(array $attrs = []): ModifierGroup
    {
        $group = ModifierGroup::create(array_merge([
            'name' => 'Cheese', 'is_required' => true, 'is_multiple' => false,
            'min_selections' => 1, 'max_selections' => 1, 'is_active' => true,
            'business_type' => 'restaurant',
        ], $attrs));
        $group->options()->create(['name' => 'Extra Cheese', 'extra_price' => 50, 'is_active' => true]);

        return $group;
    }

    public function test_admin_creates_modifier_group_with_options(): void
    {
        $res = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/modifiers/groups', [
                'name' => 'Spice Level',
                'is_required' => true,
                'max_selections' => 1,
                'options' => [
                    ['name' => 'Mild', 'extra_price' => 0, 'is_default' => true],
                    ['name' => 'Hot', 'extra_price' => 20],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.name', 'Spice Level')
            ->assertJsonCount(2, 'data.options');

        $this->assertDatabaseHas('modifier_groups', ['name' => 'Spice Level']);
        $this->assertDatabaseHas('modifier_options', ['modifier_group_id' => $res->json('data.id'), 'name' => 'Hot']);
    }

    public function test_attach_group_to_product_and_order_with_modifier(): void
    {
        $group = $this->makeModifierGroup();
        $product = $this->product(['name' => 'Pizza', 'selling_price' => 200]);
        $option = $group->options()->first();

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/products/{$product->id}/modifiers", ['group_ids' => [$group->id]])
            ->assertOk();

        $cashier = $this->cashier();
        $res = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/orders', [
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 1, 'modifiers' => [['option_id' => $option->id]]],
                ],
                'payment_method' => 'cash',
            ])
            ->assertStatus(201);

        // 200 (line) + 50 (extra cheese) = 250 subtotal.
        $this->assertEquals(250.0, (float) $res->json('data.subtotal'));
        $this->assertDatabaseHas('pos_order_item_modifiers', ['option_name' => 'Extra Cheese', 'extra_price' => 50]);
    }

    public function test_required_modifier_group_must_be_selected(): void
    {
        $group = $this->makeModifierGroup();
        $product = $this->product(['name' => 'Pizza', 'selling_price' => 200]);
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/products/{$product->id}/modifiers", ['group_ids' => [$group->id]])
            ->assertOk();

        // Required group selected -> 422.
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/orders', [
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
                'payment_method' => 'cash',
            ])
            ->assertStatus(422);
    }

    /**
     * A required "Size"-style group is the reported failure: a held order of
     * such a product must carry the selected option (and its extra price) so a
     * resumed cart checks out cleanly, and must reject an unselected required
     * group just like the order path does.
     */
    public function test_held_order_with_required_modifier_persists_selection_and_price(): void
    {
        $group = ModifierGroup::create([
            'name' => 'Size', 'is_required' => true, 'is_multiple' => false,
            'min_selections' => 1, 'max_selections' => 1, 'is_active' => true,
            'business_type' => 'restaurant',
        ]);
        $option = $group->options()->create(['name' => 'Large', 'extra_price' => 100, 'is_active' => true]);
        $product = $this->product(['name' => 'Chicken Tikka', 'selling_price' => 800]);

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/products/{$product->id}/modifiers", ['group_ids' => [$group->id]])
            ->assertOk();

        $res = $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/held-orders', [
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 2, 'modifiers' => [['option_id' => $option->id]]],
                ],
            ])
            ->assertStatus(201);

        // 800 × 2 base + 100 extra (added once per line, matching the order
        // path) = 1700 subtotal; the snapshot is persisted.
        $this->assertEquals('1700.00', $res->json('data.subtotal'));
        $this->assertSame('Large', $res->json('data.items.0.modifiers.0.option_name'));
        $this->assertDatabaseHas('held_orders', ['subtotal' => '1700.00']);
    }

    public function test_held_order_rejects_missing_required_modifier(): void
    {
        $group = $this->makeModifierGroup();
        $product = $this->product(['name' => 'Pizza', 'selling_price' => 200]);
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/products/{$product->id}/modifiers", ['group_ids' => [$group->id]])
            ->assertOk();

        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/held-orders', [
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->assertStatus(422);
    }

    /**
     * Multiple cart lines with different option selections: each line keeps its
     * own snapshot and the extra prices are summed into the order subtotal.
     */
    public function test_order_with_multiple_lines_each_with_distinct_modifiers(): void
    {
        $group = $this->makeModifierGroup(); // required "Cheese" group
        $optA = $group->options()->first();  // Extra Cheese +50
        $optB = $group->options()->create(['name' => 'Double Cheese', 'extra_price' => 90, 'is_active' => true]);

        $pizza = $this->product(['name' => 'Pizza A', 'selling_price' => 200]);
        $burger = $this->product(['name' => 'Burger B', 'selling_price' => 300]);
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/products/{$pizza->id}/modifiers", ['group_ids' => [$group->id]])
            ->assertOk();
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/products/{$burger->id}/modifiers", ['group_ids' => [$group->id]])
            ->assertOk();

        $res = $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/orders', [
                'items' => [
                    ['product_id' => $pizza->id, 'quantity' => 1, 'modifiers' => [['option_id' => $optA->id]]],
                    ['product_id' => $burger->id, 'quantity' => 1, 'modifiers' => [['option_id' => $optB->id]]],
                ],
                'payment_method' => 'cash',
            ])
            ->assertStatus(201);

        // (200 + 50) + (300 + 90) = 640.
        $this->assertEquals(640.0, (float) $res->json('data.subtotal'));
        $this->assertDatabaseHas('pos_order_item_modifiers', ['option_name' => 'Extra Cheese', 'extra_price' => 50]);
        $this->assertDatabaseHas('pos_order_item_modifiers', ['option_name' => 'Double Cheese', 'extra_price' => 90]);
    }

    // ---- Split / merge / move ----------------------------------------------

    public function test_split_bill_moves_lines_to_new_order(): void
    {
        $order = $this->makeOrder($this->cashier());
        $itemA = $this->addItem($order, $this->product(['name' => 'A', 'selling_price' => 100]));
        $itemB = $this->addItem($order, $this->product(['name' => 'B', 'selling_price' => 50]));

        $res = $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/orders/{$order->id}/split", ['item_ids' => [$itemA->id]])
            ->assertStatus(201);

        $splitId = $res->json('data.split.id');
        $this->assertNotEquals($order->id, $splitId);

        // Line A moved to the split order; line B stays on the original.
        $this->assertDatabaseHas('pos_order_items', ['id' => $itemA->id, 'pos_order_id' => $splitId]);
        $this->assertDatabaseHas('pos_order_items', ['id' => $itemB->id, 'pos_order_id' => $order->id]);
    }

    public function test_merge_orders_combines_lines(): void
    {
        $source = $this->makeOrder($this->cashier(), ['status' => 'pending']);
        $target = $this->makeOrder($this->cashier(), ['status' => 'pending']);
        $item = $this->addItem($source, $this->product(['name' => 'Moved', 'selling_price' => 100]));

        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/orders/{$source->id}/merge", ['target_order_id' => $target->id])
            ->assertOk();

        $this->assertDatabaseHas('pos_order_items', ['id' => $item->id, 'pos_order_id' => $target->id]);
        $this->assertDatabaseHas('pos_orders', ['id' => $source->id, 'status' => 'merged']);
    }

    public function test_move_items_between_orders(): void
    {
        $from = $this->makeOrder($this->cashier());
        $to = $this->makeOrder($this->cashier());
        $item = $this->addItem($from, $this->product());

        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/orders/{$from->id}/move-items", [
                'target_order_id' => $to->id,
                'item_ids' => [$item->id],
            ])
            ->assertOk();

        $this->assertDatabaseHas('pos_order_items', ['id' => $item->id, 'pos_order_id' => $to->id]);
    }

    // ---- Recipe / food cost / ingredient deduction --------------------------

    public function test_sale_deducts_ingredients_and_records_food_cost(): void
    {
        $flour = $this->product(['name' => 'Flour', 'sku' => 'FLOUR-RM', 'purchase_price' => 10, 'selling_price' => 0, 'stock_quantity' => 100]);
        $biryani = $this->product(['name' => 'Biryani', 'sku' => 'BIR-RM', 'purchase_price' => 40, 'selling_price' => 100, 'stock_quantity' => 50]);

        $recipe = Recipe::create(['product_id' => $biryani->id, 'name' => 'Biryani Recipe', 'yield_qty' => 1, 'cost' => 20]);
        $recipe->ingredients()->create(['ingredient_product_id' => $flour->id, 'qty' => 2, 'unit' => 'kg']);

        $cashier = $this->cashier();
        $res = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/orders', [
                'items' => [['product_id' => $biryani->id, 'quantity' => 3]],
                'payment_method' => 'cash',
            ])
            ->assertStatus(201);

        // 3 Biryani × 2kg flour = 6kg deducted -> 100-6 = 94. Food cost = 3 × 20.
        $this->assertDatabaseHas('products', ['id' => $flour->id, 'stock_quantity' => 94]);
        $this->assertDatabaseHas('pos_orders', ['id' => $res->json('data.id'), 'food_cost' => 60.0]);
        $this->assertDatabaseHas('pos_order_items', ['pos_order_id' => $res->json('data.id'), 'food_cost' => 60.0]);
        // A KOT is printed automatically for a restaurant sale.
        $this->assertDatabaseHas('kitchen_tickets', ['pos_order_id' => $res->json('data.id')]);
    }

    // ---- Waiter / service charge --------------------------------------------

    public function test_waiter_assignment_and_service_charge(): void
    {
        $waiter = $this->waiter();
        $order = $this->makeOrder($this->cashier(), ['waiter_id' => $waiter->id]);

        $this->actingAs($this->cashier(), 'sanctum')
            ->getJson("/api/v1/restaurant/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.waiter.name', 'Waiter');

        $product = $this->product(['selling_price' => 100]);
        $res = $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/orders', [
                'items' => [['product_id' => $product->id, 'quantity' => 2]],
                'waiter_id' => $waiter->id,
                'service_charge_rate' => 10,
                'payment_method' => 'cash',
            ])
            ->assertStatus(201);

        // 200 taxable × 10% = 20 service charge -> total 220.
        $this->assertEquals(20.0, (float) $res->json('data.service_charge'));
        $this->assertEquals(220.0, (float) $res->json('data.total'));
    }

    // ---- Delivery -----------------------------------------------------------

    public function test_delivery_order_requires_address_and_rider_assignment(): void
    {
        $product = $this->product();
        $cashier = $this->cashier();

        // Delivery without an address -> 422.
        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/orders', [
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
                'order_type' => 'delivery',
                'payment_method' => 'cash',
            ])
            ->assertStatus(422);

        $orderId = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/orders', [
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
                'order_type' => 'delivery',
                'delivery_address' => 'House 12, Main Road',
                'delivery_charge' => 100,
                'payment_method' => 'cash',
            ])
            ->assertStatus(201)
            ->json('data.id');

        $rider = Rider::create(['name' => 'Ali', 'phone' => '+1000000', 'status' => 'available', 'business_type' => 'restaurant', 'is_active' => true]);

        $res = $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/deliveries', ['pos_order_id' => $orderId, 'rider_id' => $rider->id])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'assigned')
            ->assertJsonPath('data.rider.name', 'Ali');

        $deliveryId = $res->json('data.id');

        $this->actingAs($cashier, 'sanctum')
            ->patchJson("/api/v1/deliveries/{$deliveryId}/status", ['status' => 'delivered'])
            ->assertOk()
            ->assertJsonPath('data.status', 'delivered');

        $this->assertDatabaseHas('deliveries', ['id' => $deliveryId, 'status' => 'delivered', 'delivered_at' => now()->toDateTimeString()]);
    }

    public function test_foodpanda_placeholder_delivery_needs_no_rider(): void
    {
        $product = $this->product();
        $orderId = $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/orders', [
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
                'order_type' => 'delivery',
                'delivery_address' => 'DHA Phase 5',
                'delivery_source' => 'foodpanda',
                'payment_method' => 'cash',
            ])
            ->json('data.id');

        // External-platform order: no in-house rider, source recorded as-is.
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/deliveries', ['pos_order_id' => $orderId, 'source' => 'foodpanda'])
            ->assertStatus(201)
            ->assertJsonPath('data.source', 'foodpanda')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.rider', null);
    }

    // ---- Deals / combos -----------------------------------------------------

    public function test_deal_creation_and_order_with_deal(): void
    {
        $pizza = $this->product(['name' => 'Pizza', 'selling_price' => 250]);
        $drink = $this->product(['name' => 'Drink', 'selling_price' => 100]);

        $dealId = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/deals', [
                'name' => 'Family Combo',
                'price' => 300,
                'items' => [
                    ['product_id' => $pizza->id, 'quantity' => 1],
                    ['product_id' => $drink->id, 'quantity' => 2],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.name', 'Family Combo')
            ->json('data.id');

        $this->assertDatabaseHas('deal_items', ['deal_id' => $dealId, 'product_id' => $drink->id, 'quantity' => 2]);

        // Sell the pizza + drink as normal lines AND record the deal charge.
        $res = $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/orders', [
                'items' => [
                    ['product_id' => $pizza->id, 'quantity' => 1],
                    ['product_id' => $drink->id, 'quantity' => 2],
                ],
                'deals' => [['deal_id' => $dealId, 'quantity' => 1]],
                'payment_method' => 'cash',
            ])
            ->assertStatus(201);

        // 250 + 200 (items) + 300 (deal) = 750 total.
        $this->assertEquals(750.0, (float) $res->json('data.total'));
        $this->assertDatabaseHas('pos_order_deals', ['pos_order_id' => $res->json('data.id'), 'name' => 'Family Combo', 'price' => 300]);
    }

    // ---- Reports ------------------------------------------------------------

    public function test_restaurant_reports_return_expected_shapes(): void
    {
        $waiter = $this->waiter();
        $table = $this->table(['status' => 'available']);
        $product = $this->product(['name' => 'Biryani', 'selling_price' => 100]);
        $flour = $this->product(['name' => 'Flour', 'purchase_price' => 10, 'stock_quantity' => 100]);
        $recipe = Recipe::create(['product_id' => $product->id, 'name' => 'Biryani', 'yield_qty' => 1]);
        $recipe->ingredients()->create(['ingredient_product_id' => $flour->id, 'qty' => 2]);

        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/orders', [
                'items' => [['product_id' => $product->id, 'quantity' => 2]],
                'waiter_id' => $waiter->id,
                'restaurant_table_id' => $table->id,
                'payment_method' => 'cash',
            ])
            ->assertStatus(201);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/restaurant/reports/item-sales')
            ->assertOk()
            ->assertJsonStructure(['data' => ['items', 'totals' => ['revenue', 'food_cost', 'gross_profit', 'margin_percent']]]);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/restaurant/reports/food-cost-vs-sales')
            ->assertOk()
            ->assertJsonStructure(['data' => ['daily', 'totals' => ['sales', 'food_cost', 'gross_profit']]]);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/restaurant/reports/waiter-performance')
            ->assertOk()
            ->assertJsonPath('data.waiters.0.waiter_name', 'Waiter')
            ->assertJsonPath('data.waiters.0.orders_count', 1);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/restaurant/reports/table-turnover')
            ->assertOk()
            ->assertJsonStructure(['data' => ['tables']]);
    }

    // ---- Module gating ------------------------------------------------------

    public function test_cashier_cannot_create_modifier_group_but_can_read(): void
    {
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/modifiers/groups', ['name' => 'X'])
            ->assertStatus(403);

        $this->actingAs($this->cashier(), 'sanctum')
            ->getJson('/api/v1/modifiers/groups')
            ->assertOk();
    }

    public function test_restaurant_routes_available_for_every_business(): void
    {
        // ISOLATED: tables + table_service_enabled are live only for the restaurant
        // vertical — a non-restaurant business (grocery) is rejected (403).
        Setting::set('business_type', 'grocery');

        $this->actingAs($this->cashier(), 'sanctum')
            ->getJson('/api/v1/restaurant/layout')
            ->assertStatus(403);

        Setting::set('business_type', 'restaurant');
        $this->actingAs($this->cashier(), 'sanctum')
            ->getJson('/api/v1/restaurant/layout')
            ->assertStatus(200);
    }
}
