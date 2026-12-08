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

    public function test_cashier_cannot_create_event(): void
    {
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/catering-events', ['title' => 'X', 'client_name' => 'Y', 'event_date' => '2026-12-25'])
            ->assertStatus(403);
    }
}
