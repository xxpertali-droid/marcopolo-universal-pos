<?php

namespace Tests\Feature;

use App\Models\CateringEvent;
use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Catering double-booking / capacity warning + raw-material shortage surfacing.
 *
 *  - availability(): advisory same-date, same-venue conflict + capacity warning
 *  - store/update responses carry warnings/conflicts (soft, non-blocking)
 *  - shortages(): aggregates upcoming event menus vs. Product::availableAt()
 */
class CateringConflictTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'catering');
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-conflict@example.com', 'phone' => '+10000005041',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function event(array $attrs = []): CateringEvent
    {
        return CateringEvent::create(array_merge([
            'title' => 'Wedding', 'client_name' => 'Ahmed', 'event_date' => '2027-02-10',
            'venue' => 'Grand Hall', 'guests' => 100, 'capacity' => 200,
            'total' => 50000, 'advance_paid' => 0, 'status' => 'confirmed',
            'business_type' => 'catering',
        ], $attrs));
    }

    private function product(array $attrs = []): Product
    {
        $category = Category::firstOrCreate(['name' => 'Catering', 'slug' => 'catering']);

        return Product::create(array_merge([
            'category_id' => $category->id,
            'name' => 'Product',
            'sku' => 'CAT-'.uniqid(),
            'purchase_price' => 50,
            'selling_price' => 100,
            'stock_quantity' => 100,
            'low_stock_threshold' => 5,
            'is_active' => true,
            'business_type' => 'catering',
        ], $attrs));
    }

    public function test_availability_reports_same_slot_conflict_and_capacity_warning(): void
    {
        Sanctum::actingAs($this->admin());
        $this->event(); // Grand Hall, 2027-02-10, guests 100, capacity 200

        $res = $this->getJson('/api/v1/catering-events/availability?'.http_build_query([
            'event_date' => '2027-02-10', 'venue' => 'Grand Hall', 'guests' => 150, 'capacity' => 200,
        ]))->assertOk();

        $this->assertTrue($res->json('data.has_conflicts'));
        $this->assertCount(1, $res->json('data.conflicts'));
        $this->assertEquals('Wedding', $res->json('data.conflicts.0.title'));
        // combined 150 + 100 = 250 > venue implied capacity 200
        $this->assertNotEmpty($res->json('data.warnings'));
    }

    public function test_availability_has_no_conflict_on_different_venue_or_date(): void
    {
        Sanctum::actingAs($this->admin());
        $this->event();

        $this->getJson('/api/v1/catering-events/availability?'.http_build_query([
            'event_date' => '2027-02-10', 'venue' => 'Other Hall', 'guests' => 150,
        ]))->assertOk()->assertJsonPath('data.has_conflicts', false);

        $this->getJson('/api/v1/catering-events/availability?'.http_build_query([
            'event_date' => '2027-02-11', 'venue' => 'Grand Hall', 'guests' => 150,
        ]))->assertOk()->assertJsonPath('data.has_conflicts', false);
    }

    public function test_availability_ignores_excluded_event(): void
    {
        Sanctum::actingAs($this->admin());
        $existing = $this->event();

        // Editing the same event must not report it as its own conflict.
        $this->getJson('/api/v1/catering-events/availability?'.http_build_query([
            'event_date' => '2027-02-10', 'venue' => 'Grand Hall', 'guests' => 120,
            'exclude_id' => $existing->id,
        ]))->assertOk()->assertJsonPath('data.has_conflicts', false);
    }

    public function test_store_response_carries_conflict_and_warning(): void
    {
        Sanctum::actingAs($this->admin());
        $this->event();

        $this->postJson('/api/v1/catering-events', [
            'title' => 'Walima', 'client_name' => 'Sara', 'event_date' => '2027-02-10',
            'venue' => 'Grand Hall', 'guests' => 150, 'capacity' => 200,
        ])->assertStatus(201)
            ->assertJsonCount(1, 'data.conflicts')
            ->assertJsonPath('data.warnings.0', 'Combined guests (250) exceed the venue\'s implied capacity (200) on 2027-02-10 at Grand Hall.');
    }

    public function test_store_warns_when_guests_exceed_capacity(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/v1/catering-events', [
            'title' => 'Party', 'client_name' => 'Ali', 'event_date' => '2027-03-01',
            'venue' => 'Lawn', 'guests' => 150, 'capacity' => 100,
        ])->assertStatus(201)
            ->assertJsonPath('data.warnings.0', 'Guests (150) exceed the stated capacity (100).');
    }

    public function test_conflicts_ignore_completed_and_cancelled(): void
    {
        Sanctum::actingAs($this->admin());
        $this->event(['status' => 'completed']);
        $this->event(['status' => 'cancelled', 'title' => 'Cancelled Party']);

        $this->getJson('/api/v1/catering-events/availability?'.http_build_query([
            'event_date' => '2027-02-10', 'venue' => 'Grand Hall', 'guests' => 150,
        ]))->assertOk()->assertJsonPath('data.has_conflicts', false);
    }

    public function test_shortages_lists_only_short_products(): void
    {
        Sanctum::actingAs($this->admin());
        $short = $this->product(['name' => 'Chicken', 'stock_quantity' => 10]);
        $ok = $this->product(['name' => 'Rice', 'stock_quantity' => 100]);

        $this->event([
            'event_date' => now()->addDays(5)->toDateString(),
            'menu' => [
                ['product_id' => $short->id, 'quantity' => 15],
                ['product_id' => $ok->id, 'quantity' => 5],
            ],
        ]);

        $res = $this->getJson('/api/v1/catering-events/shortages')->assertOk();

        $this->assertEquals(1, $res->json('data.meta.total'));
        $this->assertEquals(5, $res->json('data.meta.sum_short'));
        $this->assertEquals($short->id, $res->json('data.items.0.product_id'));
        $this->assertEquals(15, $res->json('data.items.0.required'));
        $this->assertEquals(10, $res->json('data.items.0.available'));
        $this->assertEquals(5, $res->json('data.items.0.short'));
    }

    public function test_shortages_exclude_completed_events_and_other_verticals(): void
    {
        Sanctum::actingAs($this->admin());
        $short = $this->product(['name' => 'Beef', 'stock_quantity' => 10]);

        $this->event([
            'event_date' => now()->addDays(5)->toDateString(),
            'menu' => [['product_id' => $short->id, 'quantity' => 15]],
        ]);
        // Completed → excluded.
        $this->event([
            'title' => 'Past Wedding', 'status' => 'completed', 'event_date' => now()->subDays(2)->toDateString(),
            'menu' => [['product_id' => $short->id, 'quantity' => 99]],
        ]);
        // Other vertical → excluded by activeBusinessScope().
        $this->event([
            'title' => 'Hotel Banquet', 'business_type' => 'hotel', 'event_date' => now()->addDays(6)->toDateString(),
            'menu' => [['product_id' => $short->id, 'quantity' => 200]],
        ]);

        $res = $this->getJson('/api/v1/catering-events/shortages')->assertOk();
        $this->assertEquals(1, $res->json('data.meta.total'));
        $this->assertEquals(5, $res->json('data.items.0.short'));
    }

    public function test_shortages_empty_when_no_upcoming_events(): void
    {
        Sanctum::actingAs($this->admin());

        $this->getJson('/api/v1/catering-events/shortages')->assertOk()
            ->assertJsonPath('data.meta.total', 0)
            ->assertJsonPath('data.items', []);
    }
}
