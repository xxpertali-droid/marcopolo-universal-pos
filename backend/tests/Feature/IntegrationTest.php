<?php

namespace Tests\Feature;

use App\Models\Backup;
use App\Models\Category;
use App\Models\Setting;
use App\Models\User;
use App\Services\BackupService;
use App\Support\BusinessType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

/**
 * Integration test across the previously implemented features:
 * business configuration, business-specific modules, categories, product
 * isolation, POS product images, currency management and backup & restore.
 *
 * Each of the nine business types is exercised end to end (configuration →
 * modules → category → product (+image) → POS sale → currency snapshot →
 * reports → vertical workflow), then the cross-module invariants are verified
 * (type switch refreshes config, no cross-type mixing, currency + historical
 * accuracy, backup/restore integrity).
 */
class IntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const TYPES = ['retail', 'grocery', 'restaurant', 'bakery', 'medical', 'hotel', 'catering', 'wholesale', 'electronics', 'garments', 'general'];

    private ?User $adminUser = null;
    private ?User $cashierUser = null;

    private function admin(): User
    {
        return $this->adminUser ??= User::create([
            'name' => 'Admin', 'email' => 'admin@int.local', 'phone' => '+1000001000',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return $this->cashierUser ??= User::create([
            'name' => 'Cashier', 'email' => 'cashier@int.local', 'phone' => '+1000001001',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function setBusiness(string $type): void
    {
        Setting::set('business_type', $type);
    }

    /** Type-relevant product fields for a vertical (the "relevant product fields"). */
    private function productFieldsFor(string $type): array
    {
        return match ($type) {
            'retail' => ['wholesale_price' => 75, 'discount_percent' => 5, 'loyalty_points' => 2],
            'grocery' => ['is_weighable' => true, 'weight_value' => 1.5, 'perishable' => true],
            'bakery' => ['is_weighable' => true, 'weight_value' => 0.5],
            'medical' => ['generic_name' => 'Paracetamol', 'dosage_strength' => '500mg', 'expiry_date' => now()->addYear()->toDateString()],
            'wholesale' => ['wholesale_price' => 80, 'min_order_qty' => 5],
            default => [],
        };
    }

    /** Create a product under the active business and return the decoded payload. */
    private function createProduct(string $type, string $name, array $extra = []): array
    {
        $cat = $this->postJson('/api/v1/categories', ['name' => $type.'-'.$name])
            ->assertStatus(201)->json('data');

        $resp = $this->postJson('/api/v1/products', array_merge([
            'category_id' => $cat['id'],
            'name' => $name,
            'purchase_price' => 50,
            'selling_price' => 100,
            'stock_quantity' => 10,
        ], $this->productFieldsFor($type), $extra));

        $resp->assertStatus(201)->assertJsonPath('success', true);

        // L1 (security-reviewer, 2026-12-15): a client-supplied `image` string is
        // no longer accepted by StoreProductRequest (the upload endpoint is the
        // only way to set a product image). Set the path on the model directly so
        // this test still verifies the image_url accessor end to end.
        $data = $resp->json('data');
        $product = \App\Models\Product::findOrFail($data['id']);
        $product->update(['image' => 'products/'.$type.'.png']);
        $data['image_url'] = $product->image_url;

        return $data;
    }

    /**
     * Run the vertical-specific workflow for a business type, if it has one.
     * The base POS (products/categories/sales) is exercised separately.
     */
    private function runVerticalWorkflow(string $type, int $productId): void
    {
        switch ($type) {
            case 'restaurant':
                $this->postJson('/api/v1/restaurant-tables', ['name' => 'T1', 'code' => 'T1-'.$productId])
                    ->assertStatus(201);
                break;
            case 'bakery':
                $this->postJson('/api/v1/recipes', ['product_id' => $productId, 'name' => 'Bread'])
                    ->assertStatus(201);
                break;
            case 'medical':
                $this->postJson('/api/v1/prescriptions', [
                    'patient_name' => 'Patient', 'items' => [['product_id' => $productId, 'quantity' => 1]],
                ])->assertStatus(201);
                break;
            case 'hotel':
                $this->postJson('/api/v1/hotel-rooms', ['number' => 'R-'.$productId, 'type' => 'Standard', 'rate_per_night' => 5000])
                    ->assertStatus(201);
                break;
            case 'catering':
                $this->postJson('/api/v1/catering-events', [
                    'title' => 'Wedding', 'client_name' => 'Client', 'event_date' => now()->addDays(7)->toDateString(),
                    'menu' => [['product_id' => $productId, 'quantity' => 20]],
                ])->assertStatus(201);
                break;
            default:
                // Base POS only — verified via products/categories/sales elsewhere.
                break;
        }
    }

    public function test_every_business_type_full_flow(): void
    {
        Sanctum::actingAs($this->admin());

        foreach (self::TYPES as $type) {
            $this->setBusiness($type);

            // 1. Business configuration + relevant modules + flags.
            $settings = $this->getJson('/api/v1/settings')->assertOk()->json('data');
            $this->assertSame($type, $settings['business_type'], "{$type}: business_type mismatch");
            $this->assertSame(BusinessType::modulesFor($type), $settings['active_modules'], "{$type}: active_modules mismatch");
            $this->assertSame(array_keys(BusinessType::flagsFor($type)), array_keys($settings['business_flags'] ?? []), "{$type}: flags mismatch");

            // 2. Category (scoped) + product with the type-relevant fields + image.
            $product = $this->createProduct($type, $type.'-Item');
            $this->assertSame($type, $product['business_type'], "{$type}: product business_type");
            $this->assertStringContainsString('/storage/products/'.$type.'.png', (string) $product['image_url'], "{$type}: image_url");

            // 3. The product is visible in its own business's catalog.
            $ids = collect($this->getJson('/api/v1/products')->assertOk()->json('data'))->pluck('id')->all();
            $this->assertContains($product['id'], $ids, "{$type}: own product missing from catalog");

            // 4. A POS sale succeeds and snapshots the display currency + rate.
            // Respect the product's configured minimum order (wholesale) so the
            // happy-path sale is valid — min-order REJECTION is covered separately
            // by WholesaleModuleTest.
            Sanctum::actingAs($this->cashier());
            $order = $this->postJson('/api/v1/orders', [
                'items' => [['product_id' => $product['id'], 'quantity' => max(1, (int) ($product['min_order_qty'] ?? 1))]],
                'payment_method' => 'cash',
            ])->assertStatus(201)->json('data');
            $this->assertNotNull($order['display_total'], "{$type}: order display_total missing");
            $this->assertNotEmpty($order['currency'], "{$type}: order currency snapshot missing");

            // 5. Financial reports render for the vertical.
            Sanctum::actingAs($this->admin());
            $this->getJson('/api/v1/reports/profit-loss')->assertOk();

            // 6. Vertical-specific workflow (where one exists).
            $this->runVerticalWorkflow($type, $product['id']);
        }
    }

    /**
     * Type-specific product fields are actually persisted (wholesale pricing,
     * medical attributes, grocery weighable/perishable).
     */
    public function test_type_specific_product_fields_persist(): void
    {
        Sanctum::actingAs($this->admin());

        $this->setBusiness('wholesale');
        $w = $this->createProduct('wholesale', 'Carton');
        $this->assertSame(80.0, (float) $w['wholesale_price']);
        $this->assertSame(5, (int) $w['min_order_qty']);

        $this->setBusiness('medical');
        $m = $this->createProduct('medical', 'Tab');
        $this->assertSame('Paracetamol', $m['generic_name']);
        $this->assertSame('500mg', $m['dosage_strength']);
        $this->assertNotNull($m['expiry_date']);

        $this->setBusiness('grocery');
        $g = $this->createProduct('grocery', 'Rice');
        $this->assertTrue($g['is_weighable']);
        $this->assertTrue($g['perishable']);
    }

    /**
     * Cross-module: switching the business type refreshes the active modules and
     * immediately hides the previous vertical's products.
     */
    public function test_switching_business_type_refreshes_config_and_isolates_products(): void
    {
        Sanctum::actingAs($this->admin());

        $this->setBusiness('restaurant');
        $restaurantProduct = $this->createProduct('restaurant', 'Karahi');
        $restaurantModules = BusinessType::modulesFor('restaurant');
        $this->assertSame($restaurantModules, $this->getJson('/api/v1/settings')->json('data.active_modules'));

        $this->setBusiness('medical');
        $medicalModules = BusinessType::modulesFor('medical');
        $this->assertSame($medicalModules, $this->getJson('/api/v1/settings')->json('data.active_modules'));

        // The restaurant product must NOT surface under medical.
        $ids = collect($this->getJson('/api/v1/products')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($restaurantProduct['id'], $ids);
        // And a restaurant category must not surface either.
        $catIds = collect($this->getJson('/api/v1/categories')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($restaurantProduct['category_id'], $catIds);
    }

    /**
     * Cross-module: a currency change propagates through the settings payload and
     * the POS, while a historical order keeps its stored base total and the
     * sale-time currency/rate snapshot.
     */
    public function test_currency_change_appears_and_history_stays_accurate(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');
        $this->putJson('/api/v1/settings', ['currency' => 'USD', 'exchange_rates' => ['USD' => 278.5]])->assertOk();

        // The settings payload reflects the display currency everywhere.
        $settings = $this->getJson('/api/v1/settings')->assertOk()->json('data');
        $this->assertSame('USD', $settings['currency']);
        $this->assertSame('USD', $settings['currency_config']['code']);
        $this->assertSame('$', $settings['currency_config']['symbol']);

        // Product is created by an admin; the sale is placed by a cashier.
        $product = $this->createProduct('restaurant', 'Item');
        Sanctum::actingAs($this->cashier());
        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product['id'], 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');
        $orderRow = \App\Models\PosOrder::find($order['id']);
        $baseTotal = (float) $orderRow->total;
        $snapRate = (float) $orderRow->exchange_rate;
        $this->assertSame('USD', $orderRow->currency);
        $this->assertEqualsWithDelta(278.5, $snapRate, 0.0001);

        // A later rate change must not rewrite the stored base total or snapshot.
        Sanctum::actingAs($this->admin());
        $this->putJson('/api/v1/settings', ['exchange_rates' => ['USD' => 290.0]])->assertOk();

        $orderRow->refresh();
        $this->assertSame($baseTotal, (float) $orderRow->total, 'stored base total changed');
        $this->assertSame($snapRate, (float) $orderRow->exchange_rate, 'sale-time rate changed');
        $this->assertSame('USD', $orderRow->currency);
    }

    /**
     * Cross-module: a backup captures the database + uploaded files and validates.
     */
    public function test_backup_captures_database_and_files_and_restore_validates(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');
        $this->createProduct('restaurant', 'BackupItem');

        $service = app(BackupService::class);

        // Full backup: archive must carry the DB dump + files archive + manifest.
        $full = $service->create('manual', 'full', $this->admin()->id, 'Integration full backup');
        $this->assertSame('completed', $full->status);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($full->path) === true);
        $this->assertNotFalse($zip->locateName('database.sql'));
        $this->assertNotFalse($zip->locateName('files.zip'));
        $this->assertNotFalse($zip->locateName('manifest.json'));
        $zip->close();

        // Integrity verification passes for the full backup.
        $verify = $service->verify($full);
        $this->assertTrue($verify['verified']);
        $this->assertTrue($verify['manifest_ok']);
        $this->assertTrue($verify['database_ok']);
        $this->assertTrue($verify['files_ok']);

        // Files-only backup verifies (no DB expected).
        $files = $service->create('manual', 'files', $this->admin()->id, 'Integration files backup');
        $vFiles = $service->verify($files);
        $this->assertTrue($vFiles['verified']);
        $this->assertNull($vFiles['database_ok']);

        // Restoring the files backup creates a verified safety backup.
        $result = $service->restore($files, $this->admin()->id);
        $this->assertTrue($result['restored_files']);
        $this->assertTrue($result['verified']);
        $this->assertArrayHasKey('safety_backup_id', $result);
        $safety = Backup::find($result['safety_backup_id']);
        $this->assertNotNull($safety);
        $this->assertSame('completed', $safety->status);
        $this->assertTrue($service->verify($safety)['verified']);
    }

    /**
     * Cross-module: POS product images load via a URL and are absent when unset.
     */
    public function test_pos_product_images_load_via_url(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('retail');

        $withImage = $this->createProduct('retail', 'WithImage');
        $this->assertStringContainsString('/storage/products/retail.png', (string) $withImage['image_url']);

        $noImage = $this->postJson('/api/v1/products', [
            'category_id' => Category::create(['name' => 'NoImgCat', 'slug' => 'noimgcat', 'business_type' => 'retail'])->id,
            'name' => 'NoImage', 'purchase_price' => 1, 'selling_price' => 2, 'stock_quantity' => 1,
        ])->assertStatus(201)->json('data');
        $this->assertNull($noImage['image_url']);
    }
}
