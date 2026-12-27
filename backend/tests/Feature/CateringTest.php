<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CateringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The catering vertical must be active for the events module routes.
        \App\Models\Setting::set('business_type', 'catering');
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-cat@example.com', 'phone' => '+10000005001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier', 'email' => 'cashier-cat@example.com', 'phone' => '+10000005002',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function dish(string $name, string $sku, float $price, int $stock): Product
    {
        $category = Category::firstOrCreate(['name' => 'Catering', 'slug' => 'catering']);

        return Product::create([
            'category_id' => $category->id, 'name' => $name, 'sku' => $sku,
            'purchase_price' => $price * 0.5, 'selling_price' => $price,
            'stock_quantity' => $stock, 'low_stock_threshold' => 5, 'is_active' => true,
        ]);
    }

    public function test_advance_is_capped_at_total(): void
    {
        $admin = $this->admin();
        $biryani = $this->dish('Biryani', 'BIRY', 500, 50);

        $eventId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2026-12-25',
                'guests' => 50, 'menu' => [['product_id' => $biryani->id, 'quantity' => 10]],
                'total' => 10000,
            ])
            ->assertStatus(201)
            ->json('data.id');

        // Overpay -> advance capped at total.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/catering-events/{$eventId}/advance", ['amount' => 20000])
            ->assertOk()
            ->assertJsonPath('data.advance_paid', '10000.00');
    }

    public function test_total_is_derived_when_client_sends_null(): void
    {
        $admin = $this->admin();
        $biryani = $this->dish('Biryani', 'BIRY-NULL', 500, 50);

        // The POS form sends `total: null` when it relies on the server to price
        // the menu. This must not insert NULL into the NOT NULL `total` column;
        // the server derives it from the line items (unit_price × quantity).
        $eventId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2026-12-25',
                'guests' => 50,
                'menu' => [['product_id' => $biryani->id, 'quantity' => 10, 'unit_price' => 500]],
                'total' => null,
            ])
            ->assertStatus(201)
            ->json('data.id');

        // 10 × 500 = 5000, not null.
        $this->assertDatabaseHas('catering_events', ['id' => $eventId, 'total' => '5000.00']);
    }

    public function test_total_falls_back_to_selling_price_when_menu_has_no_unit_price(): void
    {
        $admin = $this->admin();
        $biryani = $this->dish('Biryani', 'BIRY-FB', 750, 50);

        $eventId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2026-12-25',
                'menu' => [['product_id' => $biryani->id, 'quantity' => 4]],
                'total' => null,
            ])
            ->assertStatus(201)
            ->json('data.id');

        // No unit_price -> product selling_price (750) × 4 = 3000.
        $this->assertDatabaseHas('catering_events', ['id' => $eventId, 'total' => '3000.00']);
    }

    public function test_explicit_total_is_kept(): void
    {
        $admin = $this->admin();
        $biryani = $this->dish('Biryani', 'BIRY-KEEP', 500, 50);

        $eventId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2026-12-25',
                'menu' => [['product_id' => $biryani->id, 'quantity' => 10, 'unit_price' => 500]],
                'total' => 9000,
            ])
            ->assertStatus(201)
            ->json('data.id');

        // An explicit total stays authoritative (negotiated rate).
        $this->assertDatabaseHas('catering_events', ['id' => $eventId, 'total' => '9000.00']);
    }

    public function test_per_head_pricing_derives_total_when_model_is_set(): void
    {
        $biryani = $this->dish('Biryani', 'CAT-B-'.uniqid(), 750, 100);
        $resp = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Wedding', 'client_name' => 'Ali',
                'event_date' => now()->addDays(5)->toDateString(),
                'pricing_mode' => 'per_head', 'per_head_rate' => 1000,
                'guests' => 200,
                'menu' => [['product_id' => $biryani->id, 'quantity' => 10]],
                'total' => null,
            ])->assertStatus(201);

        // The pricing model is the primary quote: 1000 × 200 = 200000 (the menu
        // is just the dishes under that rate, so it is not added again).
        $this->assertDatabaseHas('catering_events', ['id' => $resp->json('data.id'), 'total' => '200000.00']);
    }

    public function test_package_pricing_adds_extras_and_subtracts_discount(): void
    {
        $resp = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Corporate', 'client_name' => 'Fatima',
                'event_date' => now()->addDays(3)->toDateString(),
                'pricing_mode' => 'package', 'package_price' => 50000,
                'discount' => 5000,
                'extra_items' => [['description' => 'Decor', 'amount' => 3000]],
                'total' => null,
            ])->assertStatus(201);

        // 50000 + 3000 − 5000 = 48000.
        $this->assertDatabaseHas('catering_events', ['id' => $resp->json('data.id'), 'total' => '48000.00']);
    }

    public function test_pricing_model_fields_are_stored_and_returned(): void
    {
        $resp = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Party', 'client_name' => 'Zara',
                'event_date' => now()->addDays(2)->toDateString(),
                'pricing_mode' => 'per_head', 'per_head_rate' => 1500, 'guests' => 100,
                'event_type' => 'party', 'capacity' => 120, 'terms' => '50% advance',
                'total' => null,
            ])->assertStatus(201);

        $resp->assertJsonPath('data.pricing_mode', 'per_head')
            ->assertJsonPath('data.per_head_rate', '1500.00')
            ->assertJsonPath('data.guests', 100)
            ->assertJsonPath('data.total', '150000.00');
    }

    public function test_pricing_mode_validation_rejects_unknown_value(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Invalid', 'client_name' => 'Ali',
                'event_date' => now()->addDays(1)->toDateString(),
                'pricing_mode' => 'per_guest', 'total' => null,
            ])->assertStatus(422);
    }

    public function test_convert_creates_order_and_decrements_stock(): void
    {
        $admin = $this->admin();
        $biryani = $this->dish('Biryani', 'BIRY2', 500, 50);

        $eventId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2026-12-25',
                'menu' => [['product_id' => $biryani->id, 'quantity' => 10]],
                'advance_paid' => 2000,
            ])
            ->assertStatus(201)
            ->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/catering-events/{$eventId}/convert")
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'paid');

        // 10 * 500 = 5000 subtotal; stock 50 -> 40.
        $this->assertDatabaseHas('products', ['id' => $biryani->id, 'stock_quantity' => 40]);
        $this->assertDatabaseHas('catering_events', ['id' => $eventId, 'status' => 'confirmed']);
    }

    public function test_convert_fails_gracefully_when_menu_product_was_soft_deleted(): void
    {
        $admin = $this->admin();
        $biryani = $this->dish('Biryani', 'BIRY-DEL', 500, 50);

        $eventId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2026-12-25',
                'menu' => [['product_id' => $biryani->id, 'quantity' => 10]],
            ])
            ->assertStatus(201)
            ->json('data.id');

        // The dish is removed from the catalog after the event was booked.
        $biryani->delete();

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/catering-events/{$eventId}/convert")
            ->assertStatus(422)
            ->assertJsonValidationErrors('menu')
            ->assertJsonPath('message', 'Biryani is no longer available. Edit the event menu to remove it.');
    }

    public function test_convert_fails_gracefully_when_menu_product_was_deactivated(): void
    {
        $admin = $this->admin();
        $biryani = $this->dish('Biryani', 'BIRY-INACTIVE', 500, 50);

        $eventId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2026-12-25',
                'menu' => [['product_id' => $biryani->id, 'quantity' => 10]],
            ])
            ->assertStatus(201)
            ->json('data.id');

        // The dish is taken off the menu (deactivated) before conversion.
        $biryani->update(['is_active' => false]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/catering-events/{$eventId}/convert")
            ->assertStatus(422)
            ->assertJsonValidationErrors('menu')
            ->assertJsonPath('message', 'Biryani is no longer available. Edit the event menu to remove it.');
    }

    public function test_menu_stores_product_names_for_view_and_error_display(): void
    {
        $admin = $this->admin();
        $biryani = $this->dish('Zafrani Biryani', 'BIRY-NAME', 500, 50);

        $resp = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2026-12-25',
                'menu' => [['product_id' => $biryani->id, 'quantity' => 10]],
            ])
            ->assertStatus(201);

        // The menu snapshot carries the dish name, so the frontend can render it
        // even after the product is deactivated or deleted.
        $this->assertSame('Zafrani Biryani', $resp->json('data.menu.0.name'));

        // The name is persisted, not just present in the response.
        $this->assertDatabaseHas('catering_events', ['id' => $resp->json('data.id')]);
        $stored = \App\Models\CateringEvent::find($resp->json('data.id'));
        $this->assertSame('Zafrani Biryani', $stored->menu[0]['name']);
    }

    public function test_cashier_cannot_create_event(): void
    {
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/catering-events', ['title' => 'X', 'client_name' => 'Y', 'event_date' => '2026-12-25'])
            ->assertStatus(403);
    }

    public function test_advance_is_rejected_on_completed_event(): void
    {
        $admin = $this->admin();
        $eventId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2026-12-25',
                'total' => 10000, 'status' => 'completed',
            ])->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/catering-events/{$eventId}/advance", ['amount' => 1000])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_advance_is_rejected_on_cancelled_event(): void
    {
        $admin = $this->admin();
        $eventId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2026-12-25',
                'total' => 10000, 'status' => 'cancelled',
            ])->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/catering-events/{$eventId}/advance", ['amount' => 1000])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_create_clamps_advance_to_total(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2026-12-25',
                'total' => 10000, 'advance_paid' => 25000,
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.advance_paid', '10000.00')
            ->assertJsonPath('data.balance', 0);
    }

    public function test_quotation_and_in_preparation_statuses_are_accepted(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Quoted', 'client_name' => 'Ahmed', 'event_date' => '2026-12-25',
                'total' => 5000, 'status' => 'quotation',
            ])->assertStatus(201)->assertJsonPath('data.status', 'quotation');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Cooking', 'client_name' => 'Ali', 'event_date' => '2026-12-25',
                'total' => 5000, 'status' => 'in_preparation',
            ])->assertStatus(201)->assertJsonPath('data.status', 'in_preparation');
    }

    public function test_stats_returns_database_driven_dashboard_figures(): void
    {
        $admin = $this->admin();
        $today = now()->toDateString();

        // Confirmed event today (partly paid).
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/catering-events', [
            'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => $today,
            'total' => 10000, 'advance_paid' => 2000, 'status' => 'confirmed',
        ])->assertStatus(201);

        // Completed event today (fully paid).
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/catering-events', [
            'title' => 'Corporate', 'client_name' => 'Fatima', 'event_date' => $today,
            'total' => 5000, 'advance_paid' => 5000, 'status' => 'completed',
        ])->assertStatus(201);

        // Future inquiry (unpaid).
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/catering-events', [
            'title' => 'Birthday', 'client_name' => 'Ahmed', 'event_date' => now()->addDays(5)->toDateString(),
            'total' => 20000, 'status' => 'inquiry',
        ])->assertStatus(201);

        $stats = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/catering-events/stats')
            ->assertOk()
            ->json('data');

        $this->assertSame(3, $stats['total_events']);
        $this->assertSame(2, $stats['today_events']);
        $this->assertSame(1, $stats['pending_enquiries']);
        $this->assertSame(1, $stats['confirmed_bookings']);
        $this->assertSame(1, $stats['completed_events']);
        $this->assertSame(2, $stats['total_customers']);
        // Whole-number money values serialize as integers in JSON.
        $this->assertSame(35000, $stats['gross_total']);
        $this->assertSame(7000, $stats['advances']);
        $this->assertSame(28000, $stats['outstanding']);
        $this->assertCount(3, $stats['status_distribution']);
    }
}
