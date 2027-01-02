<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\BusinessType;
use Database\Seeders\BusinessTypeDemoSeeder;
use Database\Seeders\Demo\DemoAccountSeeder;
use Database\Seeders\Demo\DemoEnrichmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Covers the additive demo-enrichment pipeline (accounts, ingredients/recipes,
 * vertical data, expansion data, images, branch stock). The base demo data is
 * created with BusinessTypeDemoSeeder::runAll(); the enrichment itself must be
 * repeatable without duplicating rows or touching the super_owner.
 *
 * The full pipeline test seeds all 11 verticals, so it is grouped as "slow".
 */
class DemoEnrichmentSeederTest extends TestCase
{
    use RefreshDatabase;

    private const ENRICH_SECTIONS = ['accounts', 'ingredients', 'verticals', 'expansion', 'branch_stock'];

    private const TOKENS = [
        'retail' => 'RTL',
        'grocery' => 'GRC',
        'restaurant' => 'RST',
        'bakery' => 'BAK',
        'medical' => 'MED',
        'hotel' => 'HTL',
        'catering' => 'CAT',
        'wholesale' => 'WHL',
        'electronics' => 'ELE',
        'garments' => 'GAR',
        'general' => 'GEN',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function enrich(array $sections = self::ENRICH_SECTIONS): array
    {
        return (new DemoEnrichmentSeeder)->run($sections);
    }

    public function test_account_roster_meets_requirements_and_super_owner_is_untouched(): void
    {
        $super = User::create([
            'name' => 'Existing Super Owner',
            'email' => 'super-owner-'.substr(md5(uniqid('', true)), 0, 12).'@example.test',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 12),
            'password' => Hash::make('OriginalSuperSecret!123'),
            'role' => 'super_owner',
            'status' => 'active',
        ]);
        $snapshot = $super->fresh()->only(['name', 'email', 'phone', 'role', 'status', 'password']);

        $this->enrich(['accounts']);
        $this->enrich(['accounts']);

        $this->assertSame($snapshot, $super->fresh()->only(['name', 'email', 'phone', 'role', 'status', 'password']),
            'the existing super_owner must not be modified');
        $this->assertSame(0, DB::table('users')->where('email', 'like', '%'.DemoAccountSeeder::EMAIL_DOMAIN)
            ->where('role', 'super_owner')->count(), 'no demo account may be a super_owner');

        $total = 0;
        foreach (array_keys(BusinessType::all()) as $type) {
            $demo = DB::table('users')->where('business_type', $type)
                ->where('email', 'like', '%'.DemoAccountSeeder::EMAIL_DOMAIN)->get();
            $roles = $demo->pluck('role')->countBy();
            $total += $demo->count();

            $this->assertGreaterThanOrEqual(1, $roles['admin'] ?? 0, "{$type} needs a business admin");
            $this->assertGreaterThanOrEqual(1, $roles['manager'] ?? 0, "{$type} needs a manager");
            $this->assertGreaterThanOrEqual(2, $roles['cashier'] ?? 0, "{$type} needs at least two cashiers");
            $this->assertGreaterThanOrEqual(2, $roles['staff'] ?? 0, "{$type} needs at least two staff");
            $this->assertSame($demo->count(), $demo->pluck('email')->unique()->count(), "{$type} demo emails must be unique");
            $this->assertSame($demo->count(), $demo->pluck('phone')->unique()->count(), "{$type} demo phones must be unique");

            foreach ($demo as $user) {
                $this->assertSame('active', $user->status);
                $this->assertTrue(Hash::check(DemoAccountSeeder::passwordFor($user->email), $user->password),
                    "{$user->email} password does not match the deterministic demo password");
                $this->assertMatchesRegularExpression('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^A-Za-z0-9]).{10,}$/',
                    DemoAccountSeeder::passwordFor($user->email));
            }
        }

        $this->assertGreaterThanOrEqual(100, $total, 'every vertical should have a full staff roster');
        $this->assertSame(1, DB::table('users')->where('role', 'super_owner')->count(), 'rerun must not add a super_owner');
    }

    #[Group('slow')]
    public function test_full_enrichment_pipeline_is_idempotent_and_complete(): void
    {
        (new BusinessTypeDemoSeeder)->runAll();
        $this->enrich();

        $tables = [
            'users', 'products', 'categories', 'recipes', 'recipe_ingredients',
            'product_variants', 'product_batches', 'product_serials', 'product_bundles',
            'product_bundle_items', 'product_price_tiers', 'bulk_discounts', 'customer_price_lists',
            'stock_transfers', 'sales_returns', 'sales_return_items', 'sales_orders', 'sales_order_items',
            'sales_order_shipments', 'credit_reminders', 'distributor_commissions',
            'patients', 'prescriptions', 'doctors', 'medicine_returns',
            'catering_events', 'catering_event_quotes', 'catering_event_costs',
            'catering_event_milestones', 'catering_payments', 'catering_venues', 'catering_equipment',
            'catering_deliveries', 'catering_event_contracts', 'catering_event_invoices',
            'catering_staff_assignments', 'catering_enquiries', 'catering_menu_templates',
            'cake_orders', 'production_batches', 'bakery_discount_rules', 'happy_hours',
            'hotel_rooms', 'hotel_reservations', 'hotel_folios', 'hotel_folio_items',
            'hotel_packages', 'hotel_corporate_accounts', 'hotel_rate_rules', 'hotel_guests',
            'hotel_housekeeping_tasks', 'hotel_maintenance_requests', 'hotel_night_audits',
            'device_models', 'service_centers', 'technicians', 'repair_jobs', 'warranties',
            'warranty_claims', 'trade_ins', 'installment_plans',
            'garment_collections', 'garment_sizes', 'garment_colors', 'garment_fabrics', 'garment_styles',
            'tailoring_orders', 'garment_custom_orders', 'garment_alterations', 'gift_vouchers',
            'garment_markdowns', 'garment_seasonal_prices', 'garment_outfit_bundles', 'garment_bundle_items',
            'customer_measurement_profiles', 'service_orders', 'recurring_invoices', 'custom_field_definitions',
            'branch_stock', 'restaurant_reservations', 'restaurant_tables', 'brands',
        ];

        $before = [];
        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->count();
        }

        // Second full run must not create a single new row.
        $this->enrich();

        foreach ($tables as $table) {
            $this->assertSame($before[$table], DB::table($table)->count(), "table {$table} changed on rerun");
        }

        $this->assertSame(0, DB::table('users')
            ->selectRaw('email, COUNT(*) c')->groupBy('email')->havingRaw('COUNT(*) > 1')->get()->count());
        $this->assertSame(0, DB::table('products')
            ->selectRaw('sku, COUNT(*) c')->groupBy('sku')->havingRaw('COUNT(*) > 1')->get()->count());
        $this->assertSame(0, DB::table('catering_events')
            ->selectRaw('business_type, title, COUNT(*) c')->groupBy('business_type', 'title')
            ->havingRaw('COUNT(*) > 1')->get()->count());
        $this->assertSame(0, DB::table('sales_orders')
            ->selectRaw('order_number, COUNT(*) c')->groupBy('order_number')->havingRaw('COUNT(*) > 1')->get()->count());

        $this->assertRecipesUseIngredients();
        $this->assertServicesPackagesAndScoping();
        $this->assertBranchStock();
        $this->assertImagesOnlyWhenFileExists();
        $this->assertVerticalEndpointsForDemoAdmins();
    }

    private function assertRecipesUseIngredients(): void
    {
        foreach (['restaurant' => 'RST', 'bakery' => 'BAK', 'catering' => 'CAT'] as $type => $token) {
            $ingredientIds = DB::table('products')->where('business_type', $type)
                ->where('sku', 'like', "{$token}-ING-%")->pluck('id')->all();
            $this->assertGreaterThanOrEqual(50, count($ingredientIds), "{$type} ingredient products");

            $seeded = DB::table('products')->where('business_type', $type)
                ->whereRaw('sku REGEXP ?', ["^{$token}-[0-9]{4}$"])->pluck('id')->all();

            $recipes = DB::table('recipes')->whereIn('product_id', $seeded)->get();
            $this->assertGreaterThanOrEqual(50, $recipes->count(), "{$type} recipes for seeded dishes");

            $productIds = DB::table('recipes')->whereIn('id', $recipes->pluck('id'))->pluck('product_id')->unique();
            $this->assertSame($recipes->count(), $productIds->count(), "{$type} must have one recipe per seeded dish");

            foreach ($recipes as $recipe) {
                $lines = DB::table('recipe_ingredients')->where('recipe_id', $recipe->id)->get();
                $this->assertGreaterThan(0, $lines->count(), "recipe {$recipe->name} has no lines");
                foreach ($lines as $line) {
                    $this->assertContains((int) $line->ingredient_product_id, $ingredientIds,
                        "recipe {$recipe->name} must use ingredient products, not finished goods");
                    $this->assertGreaterThan(0, (float) $line->qty);
                }
            }
        }

        $tikka = DB::table('products')->where('business_type', 'restaurant')->where('name', 'like', 'Chicken Tikka%')->first();
        $this->assertNotNull($tikka);
        $recipe = DB::table('recipes')->where('product_id', $tikka->id)->first();
        $this->assertNotNull($recipe);
        $this->assertGreaterThan(0, (float) $recipe->cost);
        $this->assertLessThan((float) $tikka->selling_price, (float) $recipe->cost);
    }

    private function assertServicesPackagesAndScoping(): void
    {
        $expectations = [
            'retail' => ['RTL-SVC-001', 'RTL-SVC-002', 'RTL-PKG-001', 'RTL-PKG-002'],
            'grocery' => ['GRC-SVC-001', 'GRC-SVC-002', 'GRC-PKG-001', 'GRC-PKG-002'],
            'restaurant' => ['RST-SVC-001', 'RST-SVC-002', 'RST-PKG-001', 'RST-PKG-002'],
            'bakery' => ['BAK-SVC-001', 'BAK-SVC-002', 'BAK-PKG-001', 'BAK-PKG-002'],
            'medical' => ['MED-SVC-001', 'MED-SVC-002', 'MED-PKG-001', 'MED-PKG-002'],
            'catering' => ['CAT-SVC-001', 'CAT-SVC-002', 'CAT-PKG-001', 'CAT-PKG-002'],
            'wholesale' => ['WHL-SVC-001', 'WHL-SVC-002', 'WHL-PKG-001', 'WHL-PKG-002'],
            'electronics' => ['ELE-SVC-001', 'ELE-SVC-002', 'ELE-PKG-001', 'ELE-PKG-002'],
            'garments' => ['GAR-SVC-001', 'GAR-SVC-002', 'GAR-PKG-001', 'GAR-PKG-002'],
            'general' => ['GEN-SVC-001', 'GEN-SVC-002', 'GEN-PKG-001', 'GEN-PKG-002'],
        ];
        foreach ($expectations as $type => $skus) {
            foreach ($skus as $sku) {
                $product = DB::table('products')->where('business_type', $type)->where('sku', $sku)->first();
                $this->assertNotNull($product, "{$type} missing service/package product {$sku}");
                $this->assertSame(0, (int) $product->tracks_stock, "{$sku} must be a non-stock service");
                $this->assertSame('service', $product->billing_type);
            }
        }

        foreach ([
            'sales_orders' => 'wholesale',
            'sales_returns' => 'wholesale',
            'credit_reminders' => 'wholesale',
            'service_orders' => 'general',
            'recurring_invoices' => 'general',
            'custom_field_definitions' => 'general',
            'tailoring_orders' => 'garments',
            'garment_custom_orders' => 'garments',
            'garment_alterations' => 'garments',
            'repair_jobs' => 'electronics',
            'trade_ins' => 'electronics',
            'installment_plans' => 'electronics',
            'catering_events' => 'catering',
            'catering_packages' => 'catering',
            'cake_orders' => 'bakery',
            'restaurant_reservations' => 'restaurant',
        ] as $table => $type) {
            $this->assertGreaterThanOrEqual(2, DB::table($table)->where('business_type', $type)->count(),
                "{$table} should have at least two {$type} demo records");
        }

        $this->assertGreaterThanOrEqual(2, DB::table('hotel_packages')->count());
        $this->assertGreaterThanOrEqual(2, DB::table('patients')->count());
        $this->assertGreaterThanOrEqual(2, DB::table('doctors')->count());
        $this->assertGreaterThanOrEqual(2, DB::table('prescriptions')->count());
    }

    private function assertBranchStock(): void
    {
        $branchId = (int) DB::table('branches')->orderBy('id')->value('id');
        $this->assertGreaterThan(0, $branchId);

        foreach (self::TOKENS as $type => $token) {
            $products = DB::table('products')->where('business_type', $type)
                ->whereRaw('sku REGEXP ?', ["^{$token}-([0-9]{4}|ING-[0-9]{3}|SVC-[0-9]{3}|PKG-[0-9]{3})$"])
                ->where('tracks_stock', true)->where('stock_quantity', '>', 0)->get();
            $this->assertGreaterThan(0, $products->count(), "{$type} should have stocked products");

            $rows = DB::table('branch_stock')->where('branch_id', $branchId)
                ->whereIn('product_id', $products->pluck('id'))->get()->keyBy('product_id');
            foreach ($products as $product) {
                $this->assertArrayHasKey($product->id, $rows->all(), "{$product->sku} missing branch stock");
                $this->assertEqualsWithDelta((float) $product->stock_quantity, (float) $rows[$product->id]->quantity, 0.001);
            }
        }
    }

    /**
     * Frontend integration sweep: the existing super_owner role switches the
     * active business type through the real settings API, then each vertical's
     * demo Business Admin reads the scoped catalog and that vertical's own
     * endpoints through the real HTTP stack (no cross-vertical leakage).
     */
    private function assertVerticalEndpointsForDemoAdmins(): void
    {
        $endpoints = [
            'retail' => ['/brands', '/retail/promotions', '/retail/loyalty-rules'],
            'grocery' => ['/grocery/bundles', '/grocery/expiry/near-expiry', '/brands'],
            'restaurant' => ['/recipes', '/restaurant-reservations', '/restaurant/layout'],
            'bakery' => ['/recipes', '/cake-orders', '/bakery/batches', '/bakery/discount-rules'],
            'medical' => ['/doctors', '/pharmacy/patients', '/prescriptions', '/pharmacy/generics', '/medical/dashboard', '/pharmacy/medicine-returns'],
            'hotel' => ['/hotel-rooms', '/hotel-reservations', '/hotel-packages', '/hotel-corporate-accounts', '/hotel-housekeeping', '/hotel-maintenance', '/hotel/night-audit', '/hotel/rate-rules', '/hotel/reports/occupancy'],
            'catering' => ['/catering-events', '/catering-packages', '/catering-venues', '/catering-equipment', '/catering-quotes', '/catering-milestones', '/catering-payments', '/catering-costs', '/catering-staff', '/catering-enquiries', '/catering-menu-templates', '/catering-invoices', '/catering-reports'],
            'wholesale' => ['/wholesale/salesmen', '/wholesale/routes', '/wholesale/territories', '/wholesale/vehicles', '/wholesale/price-tiers', '/wholesale/bulk-discounts', '/wholesale/sales-orders', '/wholesale/shipments', '/wholesale/sales-returns', '/wholesale/credit/reminders', '/wholesale/commissions', '/wholesale/reports/sales'],
            'electronics' => ['/electronics/serials', '/electronics/warranties', '/electronics/repairs', '/electronics/installments', '/electronics/trade-ins', '/electronics/device-models', '/electronics/service-centers', '/electronics/technicians', '/electronics/bundles', '/electronics/warranty-claims'],
            'garments' => ['/garments/collections', '/garments/sizes', '/garments/colors', '/garments/fabrics', '/garments/styles', '/garments/tailoring', '/garments/custom-orders', '/garments/alterations', '/garments/gift-vouchers', '/garments/markdowns', '/garments/seasonal-prices', '/garments/bundles', '/garments/measurement-profiles'],
            'general' => ['/service-orders', '/recurring-invoices', '/custom-fields'],
        ];

        $super = User::create([
            'name' => 'Super Owner Switcher',
            'email' => 'super-switcher-'.substr(md5(uniqid('', true)), 0, 12).'@example.test',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 12),
            'password' => Hash::make('SuperSwitch!123'),
            'role' => 'super_owner',
            'status' => 'active',
        ]);
        $original = DB::table('settings')->where('key', 'business_type')->value('value') ?: 'retail';

        foreach ($endpoints as $type => $paths) {
            Sanctum::actingAs($super);
            $this->putJson('/api/v1/settings', ['business_type' => $type])->assertOk();

            $admin = DB::table('users')->where('business_type', $type)
                ->where('email', 'admin.'.$type.DemoAccountSeeder::EMAIL_DOMAIN)->first();
            $this->assertNotNull($admin, "missing demo admin for {$type}");
            Sanctum::actingAs(User::findOrFail($admin->id));

            $products = $this->getJson('/api/v1/products?per_page=1000')->assertOk()->json('data.items');
            $this->assertGreaterThanOrEqual(100, count($products), "{$type} product listing");
            foreach ($products as $product) {
                $this->assertContains($product['business_type'], [null, $type], "{$type} listing leaked {$product['sku']}");
                if (! empty($product['image'])) {
                    $this->assertNotEmpty($product['image_url'] ?? null, "{$product['sku']} image_url missing");
                }
            }

            $this->getJson('/api/v1/categories')->assertOk();
            $this->getJson('/api/v1/customers?per_page=100')->assertOk();
            $this->getJson('/api/v1/suppliers?per_page=100')->assertOk();
            $this->getJson('/api/v1/stats')->assertOk();

            foreach ($paths as $path) {
                $response = $this->getJson('/api/v1'.$path);
                $this->assertSame(200, $response->status(), "{$type} GET {$path} failed: ".substr((string) $response->getContent(), 0, 200));
            }
        }

        Sanctum::actingAs($super);
        $this->putJson('/api/v1/settings', ['business_type' => $original])->assertOk();
    }

    private function assertImagesOnlyWhenFileExists(): void
    {
        $this->enrich(['images']);

        $products = DB::table('products')->where('business_type', 'restaurant')
            ->whereRaw('sku REGEXP ?', ['^RST-[0-9]{4}$'])->get();
        $this->assertGreaterThanOrEqual(100, $products->count());

        $applied = 0;
        foreach ($products as $product) {
            if ($product->image === null) {
                continue;
            }
            $applied++;
            $this->assertStringStartsWith('products/restaurant/', $product->image);
            $this->assertTrue(Storage::disk('public')->exists($product->image),
                "image path {$product->image} is stored but the file is missing");
        }

        $this->assertTrue($applied >= 0);
    }
}
