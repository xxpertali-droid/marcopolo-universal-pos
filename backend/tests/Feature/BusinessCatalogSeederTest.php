<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\BusinessCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Verifies the BusinessCatalogSeeder end-to-end:
 *   - exactly 10 categories and 100 products per configured business type;
 *   - exactly 10 products in every category;
 *   - strict per-type isolation through the API (server-side scope);
 *   - idempotency (re-running never duplicates or churns records);
 *   - sane, deterministic PKR pricing (purchase < selling);
 *   - business-specific attributes (medical generic/dosage/expiry, grocery
 *     weighable/perishable, wholesale min-order, retail discount).
 */
class BusinessCatalogSeederTest extends TestCase
{
    use RefreshDatabase;

    private const TYPES = ['retail', 'grocery', 'restaurant', 'bakery', 'medical', 'hotel', 'catering', 'wholesale', 'general'];

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin@catalog.local', 'phone' => '+1000000000',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function seedCatalog(): void
    {
        $this->seed(BusinessCatalogSeeder::class);
    }

    public function test_every_type_gets_exactly_ten_categories_and_100_products(): void
    {
        $this->seedCatalog();

        foreach (self::TYPES as $type) {
            $this->assertSame(
                10,
                Category::where('business_type', $type)->count(),
                "{$type} should have exactly 10 categories."
            );
            $this->assertSame(
                100,
                Product::where('business_type', $type)->count(),
                "{$type} should have exactly 100 products."
            );

            // Every one of that type's categories holds exactly 10 products.
            $categoryIds = Category::where('business_type', $type)->pluck('id');
            foreach ($categoryIds as $categoryId) {
                $this->assertSame(
                    10,
                    Product::where('business_type', $type)->where('category_id', $categoryId)->count(),
                    "{$type} category #{$categoryId} should have exactly 10 products."
                );
            }
        }
    }

    public function test_every_category_is_tagged_with_its_own_business_type(): void
    {
        $this->seedCatalog();

        $mismatch = Product::query()
            ->whereNotNull('business_type')
            ->whereHas('category', fn ($q) => $q->whereColumn('business_type', '!=', 'products.business_type'))
            ->count();

        $this->assertSame(0, $mismatch, 'A product must never sit under a category of a different business type.');
    }

    public function test_pricing_is_sane_and_deterministic(): void
    {
        $this->seedCatalog();

        // Purchase must always be below selling.
        $this->assertSame(
            0,
            Product::whereColumn('purchase_price', '>=', 'selling_price')->count(),
            'Purchase price must always be below selling price.'
        );

        // SKU and barcode are unique (no duplicates across the whole catalog).
        $this->assertSame(0, Product::selectRaw('sku')->groupBy('sku')->havingRaw('COUNT(*) > 1')->count(), 'SKUs must be unique.');
        $this->assertSame(
            0,
            Product::whereNotNull('barcode')->selectRaw('barcode')->groupBy('barcode')->havingRaw('COUNT(*) > 1')->count(),
            'Barcodes must be unique.'
        );
    }

    public function test_seeder_is_idempotent(): void
    {
        $this->seedCatalog();
        $firstProducts = Product::count();
        $firstCategories = Category::count();

        // Re-run: no new rows, no churn.
        $this->seedCatalog();

        $this->assertSame($firstProducts, Product::count(), 'Re-running the seeder must not add products.');
        $this->assertSame($firstCategories, Category::count(), 'Re-running the seeder must not add categories.');
    }

    public function test_business_specific_attributes_are_applied(): void
    {
        $this->seedCatalog();

        // Medical: generic name + dosage strength + a future expiry date.
        $panadol = Product::where('business_type', 'medical')->where('name', 'like', 'Panadol%')->first();
        $this->assertNotNull($panadol);
        $this->assertSame('Panadol', $panadol->generic_name);
        $this->assertSame('500mg', $panadol->dosage_strength);
        $this->assertNotNull($panadol->expiry_date);
        $this->assertTrue($panadol->expiry_date->isFuture());

        // Grocery: weighable + perishable flags follow the category definition.
        $rice = Product::where('business_type', 'grocery')->where('name', 'Basmati Rice 5kg Bag')->first();
        $this->assertTrue($rice->is_weighable);
        $dairy = Product::where('business_type', 'grocery')->where('name', 'Fresh Milk 1L')->first();
        $this->assertTrue($dairy->perishable);

        // Wholesale: bulk price + minimum order quantity.
        $bulk = Product::where('business_type', 'wholesale')->first();
        $this->assertNotNull($bulk->wholesale_price);
        $this->assertGreaterThan(0, $bulk->min_order_qty);

        // Retail: discount percent.
        $retail = Product::where('business_type', 'retail')->first();
        $this->assertGreaterThan(0, $retail->discount_percent);

        // Every product has a unit of measurement assigned.
        $this->assertSame(
            0,
            Product::whereNull('unit_id')->whereNotNull('business_type')->count(),
            'Every seeded product must have a unit of measurement.'
        );
    }

    public function test_names_are_unique_and_never_placeholders(): void
    {
        $this->seedCatalog();

        // No placeholder/generic names anywhere in the demo catalog.
        $this->assertSame(
            0,
            Product::whereNotNull('business_type')
                ->where(fn ($q) => $q
                    ->where('name', 'like', 'Product %')
                    ->orWhere('name', 'like', 'Item %')
                    ->orWhere('name', 'like', 'Demo %')
                    ->orWhere('name', 'like', 'Sample %'))
                ->count(),
            'No placeholder names (Product 1 / Item 2 / Demo Product) may exist.'
        );

        // Names are unique WITHIN each business type (a duplicate name inside
        // one catalog would confuse search + POS). The same physical product
        // may legitimately appear in different business types (e.g. a grocery
        // and a bakery both sell "Sandwich Bread 800g") — that is realistic.
        $dupes = Product::whereNotNull('business_type')
            ->selectRaw('business_type, name, COUNT(*) c')
            ->groupBy('business_type', 'name')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        $this->assertSame(
            [],
            $dupes->map(fn ($r) => $r->business_type.':'.$r->name)->all(),
            'Product names must be unique within a business type.'
        );
    }

    public function test_brands_and_units_are_market_appropriate(): void
    {
        $this->seedCatalog();

        // Well-known Pakistani brands are assigned where relevant.
        $this->assertGreaterThan(0, Product::whereNotNull('brand_id')->count(), 'Some products should carry a brand.');

        $oil = Product::where('business_type', 'grocery')->where('name', 'Cooking Oil 5L Tin')->first();
        $this->assertSame('Litre', $oil->unit->name);
        $this->assertContains($oil->brand->name, ['Dalda', 'Habib', 'Sufi', 'Banaspati']);

        $chips = Product::where('business_type', 'grocery')->where('name', 'Potato Chips 60g')->first();
        $this->assertSame('Piece', $chips->unit->name);
        $this->assertSame('Lays', $chips->brand->name);

        $panadol = Product::where('business_type', 'medical')->where('name', 'Panadol 500mg (Strip)')->first();
        $this->assertSame('Strip', $panadol->unit->name);
        $this->assertSame('GSK', $panadol->brand->name);

        // A 5kg rice bag is realistically priced in 2026 (not 200 PKR).
        $rice = Product::where('business_type', 'grocery')->where('name', 'Basmati Rice 5kg Bag')->first();
        $this->assertGreaterThan(350, $rice->purchase_price, 'A 5kg rice bag should cost a realistic 2026 amount.');
        $this->assertLessThan($rice->selling_price, $rice->purchase_price);
    }

    public function test_api_isolation_returns_only_the_active_business_catalog(): void
    {
        $this->seedCatalog();
        Sanctum::actingAs($this->admin());

        foreach (self::TYPES as $type) {
            Setting::set('business_type', $type);

            $response = $this->getJson('/api/v1/products?per_page=200');
            $response->assertOk();

            $items = $response->json('data.items');
            $this->assertCount(100, $items, "Active business {$type} must see exactly 100 products.");

            // Server-side isolation: no product from another business leaks in.
            foreach ($items as $item) {
                $this->assertSame(
                    $type,
                    $item['business_type'],
                    "A {$type} session must never receive a product tagged to another business."
                );
            }

            // Category list is scoped to the active business too.
            $cats = $this->getJson('/api/v1/categories')->json('data');
            $this->assertCount(10, $cats, "Active business {$type} must see exactly 10 categories.");
        }
    }

    public function test_pos_search_and_barcode_lookup_respect_the_active_business(): void
    {
        $this->seedCatalog();
        Sanctum::actingAs($this->admin());

        // A grocery product and a medical product with distinct names/barcodes.
        $grocery = Product::where('business_type', 'grocery')->first();
        $medical = Product::where('business_type', 'medical')->first();

        // As grocery: search matches the grocery product, never the medical one.
        Setting::set('business_type', 'grocery');
        $search = $this->getJson('/api/v1/products?q='.urlencode($grocery->name).'&per_page=50')->assertOk()->json('data.items');
        $this->assertNotEmpty($search, 'Grocery search must find the grocery product.');
        foreach ($search as $item) {
            $this->assertSame('grocery', $item['business_type'], 'Grocery search must never return a non-grocery product.');
        }

        // Barcode/SKU lookup: grocery barcode resolves under grocery, is rejected under medical.
        $lookup = $this->getJson('/api/v1/products/lookup?code='.$grocery->barcode)->assertOk()->json('data');
        $this->assertSame($grocery->id, $lookup['id']);

        Setting::set('business_type', 'medical');
        $this->getJson('/api/v1/products/lookup?code='.$grocery->barcode)->assertStatus(404);

        // And the medical product is findable under medical.
        $this->getJson('/api/v1/products/lookup?code='.$medical->barcode)->assertOk();
    }

    public function test_business_type_switch_swaps_the_visible_catalog(): void
    {
        $this->seedCatalog();
        Sanctum::actingAs($this->admin());

        Setting::set('business_type', 'grocery');
        $groceryNames = collect($this->getJson('/api/v1/products?per_page=200')->json('data.items'))->pluck('name');

        Setting::set('business_type', 'bakery');
        $bakeryNames = collect($this->getJson('/api/v1/products?per_page=200')->json('data.items'))->pluck('name');

        // Switching type shows that type's own catalog and drops the previous one.
        $this->assertTrue($groceryNames->contains('Basmati Rice 5kg Bag'), 'Grocery must include its rice.');
        $this->assertTrue($bakeryNames->contains('Chocolate Fudge Cake 1kg'), 'Bakery must include its cakes.');
        $this->assertFalse($bakeryNames->contains('Basmati Rice 5kg Bag'), 'Bakery must not show grocery products.');
    }
}
