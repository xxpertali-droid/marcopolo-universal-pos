<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\PosOrder;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * /stats dashboard endpoint — verifies the KPI data the admin dashboard reads.
 *
 * Guards the top_products computation (a joined query over pos_order_items that
 * must qualify its columns — an unqualified `created_at`/`status` is ambiguous
 * once pos_order_items is joined) and the real expenses_today / profit_today
 * figures.
 */
class StatsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin@stats.local', 'phone' => '+1000000002',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    public function test_stats_returns_kpis_and_top_products(): void
    {
        Setting::set('business_type', 'retail');
        $admin = $this->admin();

        $cat = Category::create(['name' => 'Audio', 'slug' => 'audio-'.uniqid(), 'business_type' => 'retail']);
        $product = Product::create([
            'name' => 'Speaker', 'sku' => 'SPK-'.uniqid(), 'business_type' => 'retail',
            'category_id' => $cat->id, 'selling_price' => 500, 'purchase_price' => 300,
            'stock_quantity' => 10, 'low_stock_threshold' => 2, 'is_active' => true,
        ]);

        // A paid sale today for 3 units of the product (in the active business).
        $order = PosOrder::create([
            'order_number' => 'ORD-'.uniqid(), 'business_type' => 'retail', 'user_id' => $admin->id,
            'subtotal' => 1500, 'tax' => 0, 'discount_amount' => 0, 'total' => 1500,
            'paid_amount' => 1500, 'status' => 'paid', 'payment_method' => 'cash',
        ]);
        $order->items()->create([
            'product_id' => $product->id, 'product_name' => $product->name,
            'unit_price' => 500, 'quantity' => 3, 'line_total' => 1500,
        ]);

        Sanctum::actingAs($admin);
        $r = $this->getJson('/api/v1/stats');

        $r->assertOk();
        $data = $r->json('data');

        // KPI fields present and numeric (real data, not placeholders).
        $this->assertIsNumeric($data['revenue_today']);
        $this->assertIsNumeric($data['orders_today']);
        $this->assertIsNumeric($data['expenses_today']);
        $this->assertIsNumeric($data['profit_today']);

        // Top products: the sold product appears with the correct quantity.
        $this->assertNotEmpty($data['top_products']);
        $this->assertEquals($product->id, $data['top_products'][0]['id']);
        $this->assertEquals(3, $data['top_products'][0]['qty_sold']);
    }

    /**
     * The dashboard customer/supplier KPIs (count, receivables, payables) and the
     * vertical widget that reuses receivables are scoped to the active business —
     * a restaurant admin never totals a grocery store's customers or payables.
     */
    public function test_stats_customer_and_supplier_kpis_are_business_scoped(): void
    {
        Setting::set('business_type', 'restaurant');
        $admin = $this->admin();

        \App\Models\Customer::create(['name' => 'Mine', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16), 'balance' => 100, 'business_type' => 'restaurant']);
        \App\Models\Customer::create(['name' => 'Theirs', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16), 'balance' => 900, 'business_type' => 'grocery']);
        \App\Models\Supplier::create(['name' => 'Mine Sup', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16), 'payable' => 50, 'business_type' => 'restaurant']);
        \App\Models\Supplier::create(['name' => 'Theirs Sup', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16), 'payable' => 700, 'business_type' => 'grocery']);

        Sanctum::actingAs($admin);
        $data = $this->getJson('/api/v1/stats')->json('data');

        $this->assertEquals(1, $data['customers_count']);
        $this->assertEquals(1, $data['suppliers_count']);
        $this->assertEquals(100, $data['receivables']);
        $this->assertEquals(50, $data['payables']);

        // The wholesale widget reuses receivables and must be scoped too.
        Setting::set('business_type', 'wholesale');
        \App\Models\Customer::create(['name' => 'Wholesale Mine', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16), 'balance' => 25, 'business_type' => 'wholesale']);
        $wholesale = $this->getJson('/api/v1/stats')->json('data.vertical');
        $this->assertEquals(25, $wholesale['receivables']);
    }

    public function test_stats_top_products_are_business_scoped(): void
    {
        Setting::set('business_type', 'restaurant');
        $admin = $this->admin();

        // A sale in a DIFFERENT business must never leak into this one's top list.
        $foreignCat = Category::create(['name' => 'RetailOnly', 'slug' => 'retail-'.uniqid(), 'business_type' => 'retail']);
        $foreign = Product::create([
            'name' => 'Widget', 'sku' => 'WDG-'.uniqid(), 'business_type' => 'retail',
            'category_id' => $foreignCat->id, 'selling_price' => 100, 'purchase_price' => 50,
            'stock_quantity' => 5, 'low_stock_threshold' => 1, 'is_active' => true,
        ]);
        $foreignOrder = PosOrder::create([
            'order_number' => 'ORD-'.uniqid(), 'business_type' => 'retail', 'user_id' => $admin->id,
            'subtotal' => 200, 'tax' => 0, 'discount_amount' => 0, 'total' => 200,
            'paid_amount' => 200, 'status' => 'paid', 'payment_method' => 'cash',
        ]);
        $foreignOrder->items()->create([
            'product_id' => $foreign->id, 'product_name' => $foreign->name,
            'unit_price' => 100, 'quantity' => 2, 'line_total' => 200,
        ]);

        Sanctum::actingAs($admin);
        $r = $this->getJson('/api/v1/stats');

        $r->assertOk();
        $topIds = collect($r->json('data.top_products'))->pluck('id')->all();
        $this->assertNotContains($foreign->id, $topIds);
    }

    /**
     * The restaurant vertical exposes floor / kitchen / delivery status on the
     * dashboard, computed ONLY for the restaurant vertical (isolated).
     */
    public function test_stats_returns_restaurant_floor_and_kitchen_status(): void
    {
        Setting::set('business_type', 'restaurant');
        $admin = $this->admin();

        // A base order the kitchen ticket + delivery reference.
        $order = PosOrder::create([
            'order_number' => 'ORD-'.uniqid(), 'business_type' => 'restaurant', 'user_id' => $admin->id,
            'subtotal' => 500, 'tax' => 0, 'discount_amount' => 0, 'total' => 500,
            'paid_amount' => 500, 'status' => 'paid', 'payment_method' => 'cash',
            'order_type' => 'delivery',
        ]);

        // Floor: 2 occupied tables + 3 available.
        foreach (['occupied', 'available', 'available', 'reserved', 'available'] as $i => $status) {
            \DB::table('restaurant_tables')->insert([
                'name' => 'Table '.($i + 1), 'code' => 'T'.($i + 1), 'capacity' => 4,
                'status' => $status, 'floor' => 'Ground', 'section' => 'Main',
                'position_x' => 10, 'position_y' => 10, 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        // Kitchen: 2 pending tickets.
        foreach ([1, 2] as $i) {
            \DB::table('kitchen_tickets')->insert([
                'kot_number' => 'KOT-'.$i, 'pos_order_id' => $order->id,
                'kitchen_station_id' => null, 'status' => 'pending',
                'printed_at' => now(), 'printed_by' => $admin->id, 'reprinted_count' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        // Delivery: 1 pending (needs a rider + business_type).
        $riderId = \DB::table('riders')->insertGetId([
            'name' => 'Rider One', 'phone' => '+9200000001', 'status' => 'active',
            'vehicle_type' => 'motorcycle', 'business_type' => 'restaurant', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        \DB::table('deliveries')->insert([
            'pos_order_id' => $order->id, 'rider_id' => $riderId, 'status' => 'assigned',
            'source' => 'pos',
            'delivery_charge' => 100, 'rider_fee' => 60,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        Sanctum::actingAs($admin);
        $r = $this->getJson('/api/v1/stats');

        $r->assertOk();
        $rest = $r->json('data.restaurant');
        $this->assertNotNull($rest);
        $this->assertEquals(2, $rest['open_tables']);
        $this->assertEquals(3, $rest['tables_available']);
        $this->assertEquals(5, $rest['tables_total']);
        $this->assertEquals(2, $rest['kitchen_queue']);
        $this->assertEquals(1, $rest['pending_deliveries']);
    }

    public function test_stats_hides_restaurant_status_for_other_verticals(): void
    {
        Setting::set('business_type', 'retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/stats')
            ->assertOk()
            ->assertJsonPath('data.restaurant', null);
    }

    /**
     * Every specialized business type exposes ONLY its own dashboard widget
     * payload under `data.vertical`; the general type (and a type with no
     * vertical widgets) exposes null so the generic dashboard is unchanged.
     */
    public function test_stats_vertical_dashboard_returns_type_specific_payload(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        // Retail: real returns + discounted-product counts.
        Setting::set('business_type', 'retail');
        $cat = Category::create(['name' => 'RetailCat', 'slug' => 'rcat-'.uniqid(), 'business_type' => 'retail']);
        Product::create([
            'name' => 'Disc', 'sku' => 'D-'.uniqid(), 'business_type' => 'retail',
            'category_id' => $cat->id, 'selling_price' => 100, 'purchase_price' => 50,
            'stock_quantity' => 5, 'low_stock_threshold' => 1, 'discount_percent' => 10, 'is_active' => true,
        ]);
        $retail = $this->getJson('/api/v1/stats')->json('data.vertical');
        $this->assertIsArray($retail);
        $this->assertEquals(1, $retail['discounted_products']);
        $this->assertArrayNotHasKey('rooms_occupied', $retail);

        // Hotel: real occupancy from seeded rooms.
        Setting::set('business_type', 'hotel');
        \DB::table('hotel_rooms')->insert([
            ['number' => '101', 'floor' => '1', 'type' => 'standard', 'rate_per_night' => 5000, 'status' => 'occupied', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['number' => '102', 'floor' => '1', 'type' => 'standard', 'rate_per_night' => 5000, 'status' => 'available', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $hotel = $this->getJson('/api/v1/stats')->json('data.vertical');
        $this->assertEquals(1, $hotel['rooms_occupied']);
        $this->assertEquals(1, $hotel['rooms_available']);
        $this->assertEquals(2, $hotel['rooms_total']);
        $this->assertArrayNotHasKey('kitchen_queue', $hotel);

        // General: no vertical-specific payload.
        Setting::set('business_type', 'general');
        $this->assertNull($this->getJson('/api/v1/stats')->json('data.vertical'));
    }

    /**
     * The vertical dashboard payload is isolated: seeding a catering event on a
     * catering install never surfaces it on a wholesale install, and the
     * restaurant payload alias stays consistent with `vertical`.
     */
    public function test_stats_vertical_dashboard_is_isolated_between_types(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        Setting::set('business_type', 'catering');
        \DB::table('catering_events')->insert([
            'title' => 'Wedding', 'event_type' => 'wedding', 'client_name' => 'A',
            'event_date' => now()->addDays(5)->toDateString(), 'venue' => 'Hall',
            'guests' => 200, 'total' => 200000, 'advance_paid' => 50000,
            'status' => 'confirmed', 'business_type' => 'catering',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $catering = $this->getJson('/api/v1/stats')->json('data.vertical');
        $this->assertEquals(1, $catering['upcoming_events']);
        $this->assertEquals(50000, $catering['advance_collected']);
        $this->assertEquals(150000, $catering['balance_remaining']);
        $this->assertEquals(200, $catering['event_guests_total']);
        $this->assertArrayNotHasKey('rooms_occupied', $catering);

        // A wholesale install never sees the catering event.
        Setting::set('business_type', 'wholesale');
        $wholesale = $this->getJson('/api/v1/stats')->json('data.vertical');
        $this->assertArrayHasKey('cheques_pending', $wholesale);
        $this->assertArrayNotHasKey('upcoming_events', $wholesale);
    }

    /**
     * The restaurant payload is still exposed under the backward-compatible
     * `restaurant` key and now also under `vertical`, identically.
     */
    public function test_stats_restaurant_vertical_alias_matches(): void
    {
        Setting::set('business_type', 'restaurant');
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $data = $this->getJson('/api/v1/stats')->json('data');
        $this->assertEquals($data['restaurant'], $data['vertical']);
        $this->assertArrayHasKey('open_tables', $data['vertical']);
    }
}
