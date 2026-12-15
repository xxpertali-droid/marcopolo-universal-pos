<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\ProductCatalogRepairService;
use App\Support\ProductCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * End-to-end verification of the complete product catalog pipeline.
 *
 * The DB is the single source of truth for what the UI shows, and the repair
 * service is the non-destructive path that corrects it. These tests reproduce
 * the broken production state (stale generic demo products per vertical),
 * repair every one of the 11 verticals, and assert:
 *   - the repair yields exactly the canonical 100-product catalog per vertical;
 *   - every active product belongs to its own vertical and is in that catalog;
 *   - the authenticated API returns exactly that vertical's products (the data
 *     both the Products page and the POS read);
 *   - no product from another vertical leaks into the API response;
 *   - re-running the repair never duplicates products (idempotent).
 */
class CatalogPipelineEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private const TYPES = [
        'retail', 'grocery', 'restaurant', 'bakery', 'medical',
        'hotel', 'catering', 'wholesale', 'electronics', 'garments', 'general',
    ];

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin@pipeline.local', 'phone' => '+1000000000',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    /**
     * Monotonic counter so seeded stale products get a guaranteed-unique SKU and
     * barcode. `rand()` was the root cause of a flaky failure (1062 Duplicate
     * entry 'DEMO-STALE-CATERING-458' for 'products_products_sku_unique'): the
     * random suffix collided across the 33+ stale rows seeded in one run, and
     * since RefreshDatabase shares one schema per class, a collision aborted the
     * whole test with an integrity-constraint error.
     */
    private static int $staleSeq = 0;

    /** Seed a stale generic demo product to reproduce the broken production state. */
    private function seedStaleProduct(string $type, string $name): void
    {
        $seq = ++self::$staleSeq;
        $cat = Category::create([
            'name' => 'Generic Stale', 'slug' => 'generic-stale-'.strtolower($name),
            'business_type' => $type,
        ]);
        Product::create([
            'category_id' => $cat->id, 'business_type' => $type, 'name' => $name,
            'sku' => 'DEMO-STALE-'.strtoupper($type).'-'.str_pad((string) $seq, 3, '0', STR_PAD_LEFT),
            'barcode' => '8964'.str_pad((string) (100000000 + $seq), 9, '0', STR_PAD_LEFT),
            'purchase_price' => 100, 'selling_price' => 150,
            'stock_quantity' => 20, 'low_stock_threshold' => 5, 'is_active' => true,
        ]);
    }

    /** Each vertical's stale demo catalog is fully corrected by the repair. */
    public function test_repair_corrects_all_verticals_to_their_own_catalog(): void
    {
        $service = app(ProductCatalogRepairService::class);

        foreach (self::TYPES as $type) {
            // Reproduce the broken state: stale generic products (not in the catalog).
            $this->seedStaleProduct($type, 'Atta 10kg');
            $this->seedStaleProduct($type, 'Cooking Oil 5L');
            $this->seedStaleProduct($type, 'Cotton T-Shirt');

            $summary = collect($service->repair($type))->first();
            $this->assertSame('REPAIRED', $summary['status'], "[{$type}] repair failed: ".($summary['error'] ?? ''));

            // Exactly 100 ACTIVE products, all in the canonical catalog.
            $active = Product::where('business_type', $type)->where('is_active', true)->get();
            $this->assertSame(100, $active->count(), "[{$type}] should have 100 active products");

            $catalogNames = [];
            foreach (ProductCatalog::catalogFor($type) as [, $ps]) {
                foreach ($ps as [$n]) {
                    $catalogNames[$n] = true;
                }
            }

            foreach ($active as $p) {
                $this->assertArrayHasKey($p->name, $catalogNames, "[{$type}] '{$p->name}' is not in the {$type} catalog");
                $this->assertSame($type, $p->business_type, "[{$type}] product '{$p->name}' tagged wrong");
            }
            $this->assertCount(100, $active->pluck('name')->unique(), "[{$type}] duplicate product names after repair");

            // Exactly 10 catalog categories (the categories table has no
            // is_active column, so count by business_type).
            $this->assertSame(
                10,
                Category::where('business_type', $type)->count(),
                "[{$type}] should have 10 catalog categories"
            );

            // Every active product has a real unit.
            $this->assertSame(
                100,
                $active->whereNotNull('unit_id')->count(),
                "[{$type}] every product should have a unit assigned"
            );
        }
    }

    /** The authenticated API returns exactly the active vertical's catalog, and nothing else. */
    public function test_api_returns_only_active_verticals_catalog(): void
    {
        $service = app(ProductCatalogRepairService::class);
        foreach (self::TYPES as $type) {
            $this->seedStaleProduct($type, 'Stale '.$type);
            $service->repair($type);
        }

        Sanctum::actingAs($this->admin());

        foreach (self::TYPES as $type) {
            Setting::set('business_type', $type);

            $r = $this->getJson('/api/v1/products');
            $r->assertStatus(200);
            $returned = $r->json('data');

            $this->assertNotEmpty($returned, "[{$type}] API returned no products");

            // Every returned product belongs to THIS vertical (no foreign leak).
            foreach ($returned as $p) {
                $this->assertSame($type, $p['business_type'], "[{$type}] API leaked a foreign product '{$p['name']}'");
            }

            // The Products page and the POS both read /products; assert the count.
            $this->assertCount(100, $returned, "[{$type}] API should return exactly 100 products");
        }
    }

    /** Re-running the repair never duplicates products. */
    public function test_repair_is_idempotent_across_all_verticals(): void
    {
        $service = app(ProductCatalogRepairService::class);

        foreach (self::TYPES as $type) {
            $this->seedStaleProduct($type, 'Stale '.$type);
            $service->repair($type);

            $before = Product::where('business_type', $type)->where('is_active', true)->count();
            $again = collect($service->repair($type))->first();

            $this->assertSame(0, $again['created'], "[{$type}] second repair created products");
            $this->assertSame(0, $again['repurposed'], "[{$type}] second repair repurposed products");
            $this->assertSame(
                $before,
                Product::where('business_type', $type)->where('is_active', true)->count(),
                "[{$type}] idempotency violated"
            );
        }
    }
}
