<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Banquet / event reservations for the HOTEL vertical reuse the shared catering
 * events engine (DRY). Because hotel's module map now enables `events` +
 * `advance_orders`, the `/catering-events` routes become reachable while the
 * hotel business type is active, and events created are stamped/scoped to the
 * hotel vertical so they are fully isolated from every other vertical.
 */
class HotelBanquetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The hotel vertical must be active for the events routes to be reachable.
        Setting::set('business_type', 'hotel');
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-hotel@example.com', 'phone' => '+10000005011',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier', 'email' => 'cashier-hotel@example.com', 'phone' => '+10000005012',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function banquetDish(string $name, string $sku, float $price): Product
    {
        $category = Category::firstOrCreate(['name' => 'Banquet', 'slug' => 'banquet']);

        return Product::create([
            'category_id' => $category->id, 'name' => $name, 'sku' => $sku,
            'purchase_price' => $price * 0.5, 'selling_price' => $price,
            'stock_quantity' => 50, 'low_stock_threshold' => 5, 'is_active' => true,
            'business_type' => 'hotel', // belongs to the active (hotel) vertical
        ]);
    }

    public function test_hotel_can_create_event_and_it_is_tagged_hotel(): void
    {
        $admin = $this->admin();
        $dish = $this->banquetDish('Karahi', 'KARH', 1500);

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Corporate Dinner', 'client_name' => 'Fatima', 'event_date' => '2026-12-31',
                'guests' => 40, 'menu' => [['product_id' => $dish->id, 'quantity' => 12]],
                'total' => 25000, 'event_type' => 'party', 'pricing_mode' => 'per_head', 'per_head_rate' => 625,
            ])
            ->assertStatus(201);

        $this->assertSame('Corporate Dinner', $response->json('data.title'));
        // The stored event is stamped with the active (hotel) vertical — the
        // actual scoping proof (present() does not expose business_type).
        $this->assertDatabaseHas('catering_events', [
            'id' => $response->json('data.id'),
            'business_type' => 'hotel',
        ]);
    }

    public function test_hotel_events_are_isolated_from_other_verticals(): void
    {
        $admin = $this->admin();
        $dish = $this->banquetDish('Biryani', 'BIRY', 800);

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/catering-events', [
            'title' => 'Hotel Wedding', 'client_name' => 'Imran', 'event_date' => '2027-01-05',
            'guests' => 80, 'menu' => [['product_id' => $dish->id, 'quantity' => 20]],
            'total' => 40000,
        ])->assertStatus(201);

        // While hotel is active the list returns the hotel event.
        $hotelList = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/catering-events')->assertOk();
        $this->assertContains('Hotel Wedding', array_column($hotelList->json('data.items'), 'title'));

        // A grocery store is blocked from the events module entirely.
        Setting::set('business_type', 'grocery');
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/catering-events')->assertStatus(403);

        // A catering store can use the events engine but never sees the hotel event.
        Setting::set('business_type', 'catering');
        $cateringList = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/catering-events')->assertOk();
        $this->assertNotContains('Hotel Wedding', array_column($cateringList->json('data.items'), 'title'));
    }

    public function test_hotel_event_can_receive_advance(): void
    {
        $admin = $this->admin();
        $dish = $this->banquetDish('Dessert', 'DESS', 300);

        $eventId = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Mehndi', 'client_name' => 'Sana', 'event_date' => '2027-01-10',
                'guests' => 60, 'menu' => [['product_id' => $dish->id, 'quantity' => 15]],
                'total' => 12000,
            ])->assertStatus(201)->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/catering-events/{$eventId}/advance", ['amount' => 3000])
            ->assertOk();
    }

    public function test_cashier_cannot_create_hotel_event(): void
    {
        $cashier = $this->cashier();

        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/catering-events', [
                'title' => 'Blocked', 'client_name' => 'X', 'event_date' => '2027-01-15',
            ])
            ->assertStatus(403);
    }
}
