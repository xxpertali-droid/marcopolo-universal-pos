<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerFeedback;
use App\Models\DeliveryZone;
use App\Models\HappyHour;
use App\Models\KitchenTicket;
use App\Models\ModifierGroup;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\QrMenuToken;
use App\Models\RestaurantReservation;
use App\Models\RestaurantTable;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Restaurant vertical — operational completion.
 *
 * Covers: tips, service charge, split payments, loyalty on the dine-in settle
 * path, order priority, order scheduling, happy hours, delivery zones,
 * reservation deposits, customer feedback, QR/online ordering, and the extended
 * restaurant reports (category sales, kitchen prep-time, ingredient
 * consumption, menu engineering, wastage, daily closing, branch performance).
 */
class RestaurantCompletionTest extends TestCase
{
    use RefreshDatabase;

    private ?User $adminUser = null;
    private ?User $cashierUser = null;
    private ?User $waiterUser = null;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'restaurant');
        Setting::set('tax_rate', '0');
    }

    private function admin(): User
    {
        return $this->adminUser ??= User::create([
            'name' => 'Admin', 'email' => 'admin-rc@example.com', 'phone' => '+10000004001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return $this->cashierUser ??= User::create([
            'name' => 'Cashier', 'email' => 'cashier-rc@example.com', 'phone' => '+10000004002',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function waiter(): User
    {
        return $this->waiterUser ??= User::create([
            'name' => 'Waiter', 'email' => 'waiter-rc@example.com', 'phone' => '+10000004003',
            'password' => Hash::make('password'), 'role' => 'staff', 'status' => 'active',
        ]);
    }

    private function product(array $attrs = []): Product
    {
        $category = Category::firstOrCreate(['name' => 'Food', 'slug' => 'food-rc']);

        return Product::create(array_merge([
            'category_id' => $category->id,
            'name' => 'Biryani',
            'sku' => 'BRY-'.uniqid(),
            'purchase_price' => 40,
            'selling_price' => 100,
            'stock_quantity' => 500,
            'low_stock_threshold' => 1,
            'is_active' => true,
        ], $attrs));
    }

    private function table(array $attrs = []): RestaurantTable
    {
        return RestaurantTable::create(array_merge([
            'name' => 'T'.rand(100, 999),
            'code' => 'T'.uniqid(),
            'capacity' => 4,
            'status' => 'available',
            'floor' => 'Ground',
            'is_active' => true,
        ], $attrs));
    }

    private function openOrder(RestaurantTable $table, Product $product, array $extra = []): int
    {
        return $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/tables/{$table->id}/open", array_merge([
                'items' => [['product_id' => $product->id, 'quantity' => 2]],
                'guests_count' => 2,
                'waiter_id' => $this->waiter()->id,
            ], $extra))
            ->assertStatus(201)
            ->json('data')['id'];
    }

    // ---- Tips + service charge + split payments + loyalty ------------------

    public function test_settle_applies_tip_and_service_charge(): void
    {
        $table = $this->table();
        $product = $this->product();
        $orderId = $this->openOrder($table, $product);

        $res = $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/orders/{$orderId}/settle", [
                'method' => 'cash',
                'tip_amount' => 50,
                'service_charge_rate' => 10,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');

        $order = PosOrder::find($orderId);
        // subtotal 200, service charge 10% = 20, tip 50 => total 270
        $this->assertEquals(200, (float) $order->subtotal);
        $this->assertEquals(20, (float) $order->service_charge);
        $this->assertEquals(50, (float) $order->tip_amount);
        $this->assertEquals(270, (float) $order->total);
        $this->assertEquals($this->waiter()->id, $order->tip_waiter_id);
    }

    public function test_settle_with_split_payments_records_tenders(): void
    {
        $table = $this->table();
        $product = $this->product();
        $orderId = $this->openOrder($table, $product);

        // Need a payment method to exist for the split lines.
        \App\Models\PaymentMethod::create(['name' => 'Cash', 'code' => 'cash', 'is_active' => true, 'is_cash' => true]);
        \App\Models\PaymentMethod::create(['name' => 'Card', 'code' => 'card', 'is_active' => true, 'is_cash' => false]);

        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/orders/{$orderId}/settle", [
                'payments' => [
                    ['method_code' => 'cash', 'amount' => 150],
                    ['method_code' => 'card', 'amount' => 50],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');

        $order = PosOrder::find($orderId);
        $this->assertEquals(200, (float) $order->total);
        $this->assertGreaterThanOrEqual(1, $order->payments()->count());
    }

    public function test_settle_accrues_loyalty_for_customer(): void
    {
        $table = $this->table();
        $product = $this->product();
        $customer = Customer::create(['name' => 'Loyal Guest', 'phone' => '+10000004010', 'loyalty_points' => 0, 'total_spent' => 0]);

        $orderId = $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/tables/{$table->id}/open", [
                'items' => [['product_id' => $product->id, 'quantity' => 2]],
                'customer_id' => $customer->id,
            ])
            ->assertStatus(201)
            ->json('data.id');

        // Attach the customer (the open flow doesn't accept it directly).
        PosOrder::whereKey($orderId)->update(['customer_id' => $customer->id]);

        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/orders/{$orderId}/settle", ['method' => 'cash'])
            ->assertOk();

        $customer->refresh();
        $this->assertGreaterThanOrEqual(200, (int) $customer->loyalty_points);
    }

    // ---- Order priority + scheduling ---------------------------------------

    public function test_order_priority_updates_and_propagates_to_tickets(): void
    {
        $table = $this->table();
        $product = $this->product();
        $orderId = $this->openOrder($table, $product);

        $this->actingAs($this->cashier(), 'sanctum')
            ->patchJson("/api/v1/restaurant/orders/{$orderId}/priority", ['priority' => 'urgent'])
            ->assertOk()
            ->assertJsonPath('data.priority', 'urgent');

        $this->assertDatabaseHas('pos_orders', ['id' => $orderId, 'priority' => 'urgent']);
        $this->assertDatabaseHas('kitchen_tickets', ['pos_order_id' => $orderId, 'priority' => 'urgent']);
    }

    public function test_open_order_accepts_scheduling_and_priority(): void
    {
        $table = $this->table();
        $product = $this->product();
        $scheduled = now()->addHours(2)->toDateTimeString();

        $orderId = $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/tables/{$table->id}/open", [
                'items' => [['product_id' => $product->id, 'quantity' => 1, 'course' => 'main', 'seat_number' => 2]],
                'priority' => 'high',
                'scheduled_for' => $scheduled,
                'channel' => 'pos',
            ])
            ->assertStatus(201)
            ->json('data.id');

        $order = PosOrder::find($orderId);
        $this->assertEquals('high', $order->priority);
        $this->assertNotNull($order->scheduled_for);
        $item = $order->items()->first();
        $this->assertEquals('main', $item->course);
        $this->assertEquals(2, $item->seat_number);
    }

    // ---- Happy hours --------------------------------------------------------

    public function test_happy_hour_crud_and_active_pricing(): void
    {
        $product = $this->product();
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/happy-hours', [
                'name' => 'Lunch Deal',
                'days' => (string) now()->format('w'),
                'start_time' => '00:00',
                'end_time' => '23:59',
                'discount_type' => 'percent',
                'discount_value' => 20,
                'product_ids' => [$product->id],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.name', 'Lunch Deal');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/happy-hours/active?product_ids='.$product->id)
            ->assertOk()
            ->assertJsonPath("data.discounts.{$product->id}.happy_hour_name", 'Lunch Deal');

        $hour = HappyHour::first();
        $this->assertEquals(20.0, $hour->discountFor(100));
        $this->assertEquals(100, (float) $product->fresh()->selling_price);
    }

    public function test_happy_hour_outside_window_is_not_active(): void
    {
        $product = $this->product();
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/happy-hours', [
                'name' => 'Closed Window',
                'start_time' => '23:00',
                'end_time' => '23:01',
                'discount_type' => 'percent',
                'discount_value' => 10,
                'product_ids' => [$product->id],
            ])->assertStatus(201);

        // Force a time outside the window.
        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/happy-hours/active?product_ids='.$product->id.'&at=12:00')
            ->assertOk()
            ->assertJsonMissingPath("data.discounts.{$product->id}");
    }

    // ---- Delivery zones -----------------------------------------------------

    public function test_delivery_zone_crud_and_quote(): void
    {
        $admin = $this->admin();
        $zoneId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/delivery-zones', [
                'name' => 'DHA',
                'city' => 'Karachi',
                'delivery_fee' => 100,
                'minimum_order_amount' => 300,
            ])
            ->assertStatus(201)
            ->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/delivery-zones/quote?zone_id={$zoneId}&subtotal=500")
            ->assertOk()
            ->assertJsonPath('data.delivery_charge', 100);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/delivery-zones/quote?zone_id={$zoneId}&subtotal=100")
            ->assertStatus(422);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/delivery-zones/{$zoneId}", [
                'name' => 'DHA Updated', 'delivery_fee' => 120,
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'DHA Updated');

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/delivery-zones/{$zoneId}")
            ->assertOk();

        $this->assertDatabaseMissing('delivery_zones', ['id' => $zoneId]);
    }

    // ---- Reservation deposits ----------------------------------------------

    public function test_reservation_deposit_is_recorded(): void
    {
        $table = $this->table();

        $res = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/restaurant-reservations', [
                'restaurant_table_id' => $table->id,
                'guest_name' => 'Deposit Guest',
                'guests_count' => 4,
                'reserved_at' => now()->addHours(3)->toDateTimeString(),
                'deposit_amount' => 500,
                'deposit_paid' => true,
                'deposit_method' => 'cash',
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('restaurant_reservations', [
            'guest_name' => 'Deposit Guest',
            'deposit_amount' => 500,
            'deposit_paid' => 1,
        ]);
    }

    // ---- Customer feedback --------------------------------------------------

    public function test_feedback_crud_and_summary(): void
    {
        $table = $this->table();

        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/feedback', [
                'restaurant_table_id' => $table->id,
                'rating' => 5,
                'comment' => 'Excellent biryani',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.rating', 5);

        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/feedback', [
                'restaurant_table_id' => $table->id,
                'rating' => 3,
            ])->assertStatus(201);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/feedback')
            ->assertOk()
            ->assertJsonPath('data.summary.count', 2)
            ->assertJsonPath('data.summary.average_rating', 4);
    }

    // ---- QR menu / online ordering -----------------------------------------

    public function test_qr_token_menu_and_order_flow(): void
    {
        $table = $this->table();
        $product = $this->product(['name' => 'Karahi']);

        // Admin generates a QR token for the table.
        $token = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/qr-menu/tokens', ['restaurant_table_id' => $table->id])
            ->assertStatus(201)
            ->json('data.token');

        // Guest reads the public menu with the token.
        $this->getJson('/api/v1/qr-menu/menu?token='.$token)
            ->assertOk()
            ->assertJsonPath('data.table.name', $table->name)
            ->assertJsonStructure(['data' => ['menu', 'categories', 'deals']]);

        // Guest places an order via the QR token.
        $res = $this->postJson('/api/v1/qr-menu/orders', [
            'token' => $token,
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertStatus(201);

        $orderId = $res->json('data.order_id');
        $this->assertDatabaseHas('pos_orders', ['id' => $orderId, 'order_type' => 'dine_in', 'channel' => 'qr', 'status' => 'pending']);
        $this->assertDatabaseHas('restaurant_tables', ['id' => $table->id, 'status' => 'occupied']);

        // Guest submits feedback with the token.
        $this->postJson('/api/v1/qr-menu/feedback', ['token' => $token, 'rating' => 4])
            ->assertStatus(201);
    }

    public function test_qr_invalid_token_is_rejected(): void
    {
        $product = $this->product();

        $this->postJson('/api/v1/qr-menu/orders', [
            'token' => 'not-a-real-token',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertStatus(422);
    }

    // ---- Extended reports ---------------------------------------------------

    public function test_extended_restaurant_reports(): void
    {
        $table = $this->table();
        $product = $this->product(['name' => 'Burger']);
        $orderId = $this->openOrder($table, $product);
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/orders/{$orderId}/settle", ['method' => 'cash', 'tip_amount' => 10])
            ->assertOk();

        $admin = $this->admin();
        $from = now()->subDays(2)->toDateString();
        $to = now()->addDay()->toDateString();

        foreach ([
            'category-sales', 'kitchen-prep-time', 'ingredient-consumption',
            'menu-engineering', 'wastage', 'daily-closing', 'branch-performance',
        ] as $report) {
            $this->actingAs($admin, 'sanctum')
                ->getJson("/api/v1/restaurant/reports/{$report}?from={$from}&to={$to}")
                ->assertOk();
        }
    }

    public function test_daily_closing_includes_tips_and_methods(): void
    {
        $table = $this->table();
        $product = $this->product();
        $orderId = $this->openOrder($table, $product);
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/orders/{$orderId}/settle", ['method' => 'cash', 'tip_amount' => 25])
            ->assertOk();

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/restaurant/reports/daily-closing?date='.now()->toDateString())
            ->assertOk()
            ->assertJsonPath('data.tips', 25)
            ->assertJsonPath('data.orders_count', 1);
    }

    public function test_menu_engineering_classifies_items(): void
    {
        $table = $this->table();
        $product = $this->product(['name' => 'Pizza', 'selling_price' => 200, 'purchase_price' => 50]);
        $orderId = $this->openOrder($table, $product);
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/orders/{$orderId}/settle", ['method' => 'cash'])
            ->assertOk();

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/restaurant/reports/menu-engineering')
            ->assertOk()
            ->assertJsonPath('data.items.0.product_name', 'Pizza')
            ->assertJsonPath('data.items.0.classification', 'star');
    }

    public function test_wastage_report_totals(): void
    {
        $product = $this->product();
        \App\Models\Wastage::create([
            'product_id' => $product->id,
            'quantity' => 5,
            'reason' => 'Spoiled',
            'value' => 200,
            'entry_date' => now()->toDateString(),
            'business_type' => 'restaurant',
        ]);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/restaurant/reports/wastage')
            ->assertOk()
            ->assertJsonPath('data.totals.value', 200);
    }

    public function test_kitchen_prep_time_report(): void
    {
        $table = $this->table();
        $product = $this->product();
        $orderId = $this->openOrder($table, $product);

        $ticket = KitchenTicket::where('pos_order_id', $orderId)->first();
        $ticket->update(['started_at' => now()->subMinutes(10), 'ready_at' => now()]);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/restaurant/reports/kitchen-prep-time')
            ->assertOk()
            ->assertJsonPath('data.totals.tickets_ready', 1);
    }

    // ---- POS open-tab settle wiring ----------------------------------------

    public function test_open_or_add_appends_items_to_existing_tab(): void
    {
        $table = $this->table();
        $product = $this->product(['selling_price' => 100]);

        $firstId = $this->openOrder($table, $product);
        $res = $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/tables/{$table->id}/open", [
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
            ])
            ->assertOk();

        // Same tab, two lines, running subtotal 2×100 + 1×100.
        $this->assertEquals($firstId, $res->json('data.id'));
        $this->assertEquals(300, (float) $res->json('data.subtotal'));
        $this->assertCount(2, $res->json('data.items'));
    }

    public function test_settle_discount_and_loyalty_reduce_taxable_and_total(): void
    {
        $table = $this->table();
        $product = $this->product(['selling_price' => 100]);
        $customer = Customer::create(['name' => 'Discount Guest', 'phone' => '+10000004011', 'loyalty_points' => 0, 'total_spent' => 0]);
        $orderId = $this->openOrder($table, $product, ['customer_id' => $customer->id]);

        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/orders/{$orderId}/settle", [
                'method' => 'cash',
                'discount' => 50,
            ])
            ->assertOk();

        $order = PosOrder::find($orderId);
        // subtotal 200 − discount 50 = 150 taxable (tax_rate 0 in setUp).
        $this->assertEquals(200, (float) $order->subtotal);
        $this->assertEquals(50, (float) $order->discount_amount);
        $this->assertEquals(150, (float) $order->total);
    }

    public function test_settle_credit_requires_customer_and_posts_customer_balance(): void
    {
        $table = $this->table();
        $product = $this->product(['selling_price' => 100]);

        // No customer -> credit rejected.
        $orderId = $this->openOrder($table, $product);
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/orders/{$orderId}/settle", ['method' => 'credit'])
            ->assertStatus(422);

        // With a customer -> credit posted to the customer's ledger.
        $customer = Customer::create(['name' => 'Credit Guest', 'phone' => '+10000004012', 'loyalty_points' => 0, 'total_spent' => 0, 'balance' => 0]);
        $orderId2 = $this->openOrder($this->table(), $product, ['customer_id' => $customer->id]);
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/orders/{$orderId2}/settle", ['method' => 'credit'])
            ->assertOk();

        $order = PosOrder::find($orderId2);
        $this->assertEquals(200, (float) $order->credit_amount);
        $this->assertEquals(0, (float) $order->paid_amount);
        $this->assertEquals(200, (float) $customer->fresh()->balance);
    }

    public function test_settle_waiter_assignable_at_settlement_and_mobile_wallet_maps_to_mobile(): void
    {
        $table = $this->table();
        $product = $this->product();
        $orderId = $this->openOrder($table, $product, ['waiter_id' => null]);

        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/orders/{$orderId}/settle", [
                'method' => 'mobile_wallet',
                'waiter_id' => $this->waiter()->id,
            ])
            ->assertOk();

        $order = PosOrder::find($orderId);
        $this->assertEquals($this->waiter()->id, $order->waiter_id);
        // mobile_wallet maps to the legacy enum value `mobile`.
        $this->assertEquals('mobile', $order->payment_method);
    }

    public function test_settle_with_customer_chosen_at_settlement(): void
    {
        $table = $this->table();
        $product = $this->product();
        $orderId = $this->openOrder($table, $product); // no customer on open

        $customer = Customer::create(['name' => 'Late Guest', 'phone' => '+10000004013', 'loyalty_points' => 0, 'total_spent' => 0]);

        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/orders/{$orderId}/settle", [
                'method' => 'cash',
                'customer_id' => $customer->id,
            ])
            ->assertOk();

        $this->assertEquals($customer->id, PosOrder::find($orderId)->customer_id);
    }

    public function test_settle_service_charge_is_gated_by_business_flag(): void
    {
        Setting::set('service_charge_enabled', '0');
        $table = $this->table();
        $product = $this->product();
        $orderId = $this->openOrder($table, $product);

        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson("/api/v1/restaurant/orders/{$orderId}/settle", [
                'method' => 'cash',
                'service_charge_rate' => 10,
            ])
            ->assertOk();

        $order = PosOrder::find($orderId);
        // Flag off -> no service charge even when a rate is passed.
        $this->assertEquals(0, (float) $order->service_charge);
        $this->assertEquals(200, (float) $order->total);
    }

    public function test_waiters_endpoint_lists_active_staff(): void
    {
        $this->actingAs($this->cashier(), 'sanctum')
            ->getJson('/api/v1/restaurant/waiters')
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'name', 'role']]]);
    }
}
