<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\ProductCatalogRepairService;
use App\Support\ProductCatalog;
use Database\Seeders\BusinessTypeDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Verifies the canonical per-vertical product catalog end to end.
 *
 * Every vertical must expose its OWN dedicated 10-category x 10-product catalog
 * (no generic grocery fallback), the seeder must read the same single source of
 * truth, and the safe repair must correct stale catalogs while never deleting a
 * product or a transaction link.
 */
class ProductCatalogTest extends TestCase
{
    use RefreshDatabase;

    private const TYPES = [
        'retail', 'grocery', 'restaurant', 'bakery', 'medical',
        'hotel', 'catering', 'wholesale', 'electronics', 'garments', 'general',
    ];

    /** Every vertical loads a valid 10 x 10 catalog with unique names. */
    public function test_all_catalogs_load_and_validate(): void
    {
        foreach (self::TYPES as $type) {
            $catalog = ProductCatalog::catalogFor($type);
            $this->assertCount(10, $catalog, "[{$type}] should have 10 categories");

            $names = [];
            foreach ($catalog as [$catName, $products]) {
                $this->assertCount(10, $products, "[{$type}] category '{$catName}' should have 10 products");
                foreach ($products as $p) {
                    $this->assertCount(6, $p, "[{$type}] '{$p[0]}' must be [name, price, stock, unit, desc, attrs]");
                    $names[$p[0]] = true;
                }
            }
            $this->assertCount(100, $names, "[{$type}] must have 100 unique product names");
        }
    }

    /** The seeder reads the same single source of truth as the repair service. */
    public function test_seeder_reads_the_same_catalog(): void
    {
        foreach (self::TYPES as $type) {
            $seeder = BusinessTypeDemoSeeder::catalogFor($type);
            $catalog = ProductCatalog::catalogFor($type);
            $this->assertSame($seeder, $catalog, "[{$type}] seeder catalog must equal the canonical catalog");

            $total = array_sum(array_map(fn ($c) => count($c[1]), $seeder));
            $this->assertSame(100, $total, "[{$type}] seeder must expose 100 products");
        }
    }

    /** The generic grocery catalog must never leak into non-grocery verticals. */
    public function test_no_generic_grocery_leak(): void
    {
        $forbidden = [
            'garments' => ['Atta', 'Basmati', 'Cooking Oil', 'Sugar 1kg', 'Eggs (dozen)'],
            'electronics' => ['Atta', 'Basmati', 'Cooking Oil', 'Sugar 1kg'],
            'medical' => ['Atta', 'Basmati', 'Chicken', 'Sugar 1kg'],
            'hotel' => ['Atta', 'Basmati', 'Cooking Oil'],
            'wholesale' => ['Atta 10kg', 'Sugar 1kg', 'Basmati Rice 5kg'],
        ];

        foreach ($forbidden as $type => $terms) {
            $names = $this->names($type);
            foreach ($terms as $term) {
                $this->assertFalse(
                    in_array($term, $names, true),
                    "[{$type}] must not contain '{$term}' (generic grocery leak)"
                );
            }
        }
    }

    /** Each vertical's catalog is genuinely its own (spot check first products). */
    public function test_each_vertical_has_its_own_catalog(): void
    {
        $expectFirst = [
            'garments' => 'Men Kurta',
            'electronics' => 'Samsung Galaxy A15',
            'medical' => 'Panadol 500mg',
            'bakery' => 'Fresh Milk Bread',
            'restaurant' => 'Chicken Tikka (8 pc)',
            'hotel' => 'Room Service Meal',
        ];

        foreach ($expectFirst as $type => $first) {
            $catalog = ProductCatalog::catalogFor($type);
            $this->assertSame($first, $catalog[0][1][0][0], "[{$type}] first product should be '{$first}'");
        }

        // Wholesale must be bulk/case quantities, not single retail packs.
        $wholesaleNames = implode('|', $this->names('wholesale'));
        $this->assertTrue(
            str_contains($wholesaleNames, 'Bag') || str_contains($wholesaleNames, 'Case') || str_contains($wholesaleNames, 'Carton'),
            'wholesale must use bulk/case/carton quantities'
        );
    }

    /**
     * The repair is non-destructive, preserves IDs and transaction references,
     * corrects stale generic products, and is idempotent.
     */
    public function test_repair_is_safe_idempotent_and_preserves_references(): void
    {
        $type = 'garments';
        $catId = Category::create(['name' => 'Grocery & Staples', 'slug' => 'grocery-staples-GARM-1', 'description' => 'stale', 'business_type' => $type])->id;

        // One unreferenced stale demo product (repurposable) and one referenced
        // stale product (preserved + deactivated so history stays intact).
        $stale = Product::create([
            'category_id' => $catId, 'business_type' => $type, 'name' => 'Atta 10kg',
            'sku' => 'DEMO-GARM004', 'barcode' => '8964GARM00004',
            'purchase_price' => 840, 'selling_price' => 1400, 'stock_quantity' => 50,
            'low_stock_threshold' => 12, 'is_active' => true,
        ]);
        $referenced = Product::create([
            'category_id' => $catId, 'business_type' => $type, 'name' => 'Band-Aid Pack',
            'sku' => 'DEMO-GARM029', 'barcode' => '8964GARM00029',
            'purchase_price' => 72, 'selling_price' => 120, 'stock_quantity' => 75,
            'low_stock_threshold' => 12, 'is_active' => true,
        ]);

        $user = User::create([
            'name' => 'Admin', 'email' => 'admin@cat.local', 'phone' => '+1000000000',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
        $orderId = DB::table('pos_orders')->insertGetId([
            'order_number' => 'ORD-1', 'user_id' => $user->id,
            'subtotal' => 120, 'tax' => 0, 'total' => 120,
            'payment_method' => 'cash', 'status' => 'paid',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('pos_order_items')->insert([
            'pos_order_id' => $orderId, 'product_id' => $referenced->id,
            'product_name' => 'Band-Aid Pack', 'unit_price' => 120, 'quantity' => 1,
            'line_total' => 120, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $staleId = $stale->id;
        $referencedId = $referenced->id;

        $service = app(ProductCatalogRepairService::class);
        $summary = collect($service->repair($type))->first();

        // Nothing deleted; IDs preserved.
        $this->assertNotNull(Product::find($staleId));
        $this->assertNotNull(Product::find($referencedId));

        // Unreferenced stale product repurposed onto the real garments catalog.
        $this->assertSame('Men Kurta', Product::find($staleId)->name);
        $this->assertSame($type, Product::find($staleId)->business_type);
        $this->assertTrue((bool) Product::find($staleId)->is_active);

        // Referenced product preserved: same id + name (history-safe), deactivated.
        $this->assertSame('Band-Aid Pack', Product::find($referencedId)->name);
        $this->assertFalse((bool) Product::find($referencedId)->is_active);

        // 100 ACTIVE catalog products; exactly 10 categories; units assigned.
        $this->assertSame(100, Product::where('business_type', $type)->where('is_active', true)->count());
        $this->assertSame(10, Category::where('business_type', $type)->count());
        $this->assertGreaterThan(0, Product::where('business_type', $type)->whereNotNull('unit_id')->count());

        // A real garments catalog product exists with a proper unit and price.
        $kurta = Product::where('business_type', $type)->where('name', 'Men Kurta')->first();
        $this->assertNotNull($kurta);
        $this->assertNotNull($kurta->unit_id);
        $this->assertGreaterThan(0, (float) $kurta->selling_price);

        // Idempotent: a second repair adds no new products.
        $again = collect($service->repair($type))->first();
        $this->assertSame(0, $again['created'], 'second repair must not create products');

        // Business isolation intact: garments products are invisible to another vertical.
        Setting::set('business_type', 'electronics');
        $this->assertSame(0, Product::where('business_type', 'electronics')->where('is_active', true)->count());
    }

    /** The audit reports the stale/missing state and flips to OK after repair. */
    public function test_audit_reports_and_clears(): void
    {
        $type = 'garments';
        $catId = Category::create(['name' => 'Grocery & Staples', 'slug' => 'grocery-staples-GARM-1', 'description' => 'stale', 'business_type' => $type])->id;
        Product::create([
            'category_id' => $catId, 'business_type' => $type, 'name' => 'Atta 10kg',
            'sku' => 'DEMO-GARM004', 'barcode' => '8964GARM00004',
            'purchase_price' => 840, 'selling_price' => 1400, 'stock_quantity' => 50,
            'low_stock_threshold' => 12, 'is_active' => true,
        ]);

        $service = app(ProductCatalogRepairService::class);
        $before = collect($service->audit($type))->first();
        $this->assertSame('NEEDS_REPAIR', $before['status']);
        $this->assertGreaterThan(0, $before['stale_demo']);

        $service->repair($type);

        $after = collect($service->audit($type))->first();
        $this->assertSame('OK', $after['status']);
        $this->assertSame(0, $after['stale_demo']);
        $this->assertSame(100, $after['catalog_products']);
    }

    /** @return list<string> */
    private function names(string $type): array
    {
        $out = [];
        foreach (ProductCatalog::catalogFor($type) as [, $products]) {
            foreach ($products as [$name]) {
                $out[] = $name;
            }
        }

        return $out;
    }
}
