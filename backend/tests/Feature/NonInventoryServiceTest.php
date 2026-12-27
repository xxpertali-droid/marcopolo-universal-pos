<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Non-inventory services (per-head catering packages/menus/staff, general
 * consultation/setup, ...) are sold per guest / per visit and never consume a
 * countable unit. They must be exempt from stock validation, never be
 * stock-decremented on sale, never surface as out-of-stock in the catalog, and
 * never go negative — even when the demo seeder sells them.
 */
class NonInventoryServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Models\Setting::set('business_type', 'catering');
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-nis@example.com', 'phone' => '+10000006001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier', 'email' => 'cashier-nis@example.com', 'phone' => '+10000006002',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function dish(string $name, string $sku, float $price, int $stock, bool $tracksStock = true): Product
    {
        $category = Category::firstOrCreate(['name' => 'Catering', 'slug' => 'catering']);

        return Product::create([
            'category_id' => $category->id, 'name' => $name, 'sku' => $sku,
            'purchase_price' => $price * 0.5, 'selling_price' => $price,
            'stock_quantity' => $stock, 'tracks_stock' => $tracksStock,
            'low_stock_threshold' => 5, 'is_active' => true,
        ]);
    }

    public function test_service_is_never_refused_for_low_stock(): void
    {
        // A per-head service with zero on-hand stock must still be sellable.
        $package = $this->dish('Birthday Package (per head)', 'SRV-PKG', 1500, 0, false);

        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $package->id, 'quantity' => 100]],
            'payment_method' => 'cash',
        ])->assertStatus(201);
    }

    public function test_service_sale_does_not_decrement_stock(): void
    {
        $package = $this->dish('Milad Menu (per head)', 'SRV-MIL', 1600, 0, false);

        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $package->id, 'quantity' => 50]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        // Stock must stay exactly 0 — a service never consumes stock, so it can
        // never be driven negative by a sale.
        $this->assertDatabaseHas('products', ['id' => $package->id, 'stock_quantity' => 0]);
    }

    public function test_service_can_be_sold_when_stock_would_be_negative(): void
    {
        // Even if a service somehow carried a negative stock value, it must still
        // sell (a stock-tracked product would be refused at this point).
        $staff = $this->dish('Service Staff (per head)', 'SRV-STAFF', 400, -1, false);

        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $staff->id, 'quantity' => 10]],
            'payment_method' => 'cash',
        ])->assertStatus(201);
    }

    public function test_stock_tracked_product_is_still_refused_when_out_of_stock(): void
    {
        // Regression guard: a REAL physical product with zero stock must still be
        // refused — only services are exempt.
        $biryani = $this->dish('Chicken Biryani (kg)', 'PHY-BIRY', 900, 0, true);

        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $biryani->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('items');
    }

    public function test_stock_tracked_product_still_decrements_on_sale(): void
    {
        // Regression guard: a physical product still consumes stock on sale.
        $biryani = $this->dish('Beef Biryani (kg)', 'PHY-BIRY2', 1000, 50, true);

        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $biryani->id, 'quantity' => 5]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $this->assertDatabaseHas('products', ['id' => $biryani->id, 'stock_quantity' => 45]);
    }

    public function test_catalog_marks_service_as_not_tracking_stock(): void
    {
        // The catalog discriminator: a pax/svc entry with zero stock is a service.
        $this->assertTrue(\App\Support\ProductCatalog::isServiceEntry(['Birthday Package (per head)', 1500, 0, 'pax', 'desc', []]));
        $this->assertTrue(\App\Support\ProductCatalog::isServiceEntry(['Consultation (hr)', 2500, 0, 'svc', 'desc', []]));

        // A physical per-head consumable with stock is NOT a service.
        $this->assertFalse(\App\Support\ProductCatalog::isServiceEntry(['Chai (per head)', 100, 200, 'pax', 'desc', []]));
        // A countable physical good is never a service.
        $this->assertFalse(\App\Support\ProductCatalog::isServiceEntry(['Chicken Biryani (kg)', 900, 80, 'tray', 'desc', []]));
    }

    public function test_products_endpoint_exposes_tracks_stock(): void
    {
        $package = $this->dish('Birthday Package (per head)', 'SRV-EXPOSE', 1500, 0, false);
        $biryani = $this->dish('Chicken Biryani (kg)', 'PHY-EXPOSE', 900, 10, true);

        Sanctum::actingAs($this->admin());
        $data = $this->getJson('/api/v1/products')->assertOk()->json('data');

        $byId = collect($data)->keyBy('id');
        $this->assertTrue($byId[$package->id]['tracks_stock'] === false, 'service tracks_stock must be false');
        $this->assertTrue($byId[$biryani->id]['tracks_stock'] === true, 'physical product tracks_stock must be true');
        // A service reports an effectively-unlimited availability so the POS never
        // greys it out. The sentinel must be a value JS can parse exactly (never
        // PHP_INT_MAX, which loses precision and renders as a giant digit string).
        $this->assertSame(Product::UNLIMITED_AVAILABLE_STOCK, (int) $byId[$package->id]['available_stock'], 'service available_stock must be the safe unlimited sentinel');
        $this->assertLessThan(PHP_INT_MAX, (int) $byId[$package->id]['available_stock'], 'service sentinel must not be PHP_INT_MAX');
    }
}
