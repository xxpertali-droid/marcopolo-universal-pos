<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use Database\Seeders\Demo\DemoImageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * DemoImageSeeder must apply manifest images to seeded products without ever
 * overwriting an image the account uploaded itself (task: "image seeders must not
 * overwrite user-uploaded images"). Seeded images live under products/<vertical>/;
 * the product image upload endpoint stores user uploads at products/<random>.
 */
class DemoImageSeederTest extends TestCase
{
    use RefreshDatabase;

    private function manifestEntry(string $sku): array
    {
        $manifest = json_decode((string) file_get_contents(database_path('seeders/data/product_image_manifest.json')), true);
        foreach ($manifest as $entry) {
            if (($entry['sku'] ?? null) === $sku) {
                return $entry;
            }
        }
        $this->fail("Manifest entry for {$sku} is missing.");
    }

    private function product(string $sku, string $type, ?string $image): Product
    {
        $cat = Category::create([
            'name' => 'Seeder Cat '.substr(md5(uniqid('', true)), 0, 8),
            'slug' => 'seeder-cat-'.substr(md5(uniqid('', true)), 0, 12),
            'business_type' => $type,
        ]);

        return Product::create([
            'category_id' => $cat->id,
            'name' => 'Seeded '.$sku,
            'sku' => $sku,
            'business_type' => $type,
            'selling_price' => 100,
            'purchase_price' => 60,
            'stock_quantity' => 10,
            'low_stock_threshold' => 2,
            'is_active' => true,
            'image' => $image,
        ]);
    }

    public function test_seeded_product_without_image_receives_the_manifest_image(): void
    {
        Storage::fake('public');
        $entry = $this->manifestEntry('GRC-0001');
        Storage::disk('public')->put($entry['image_path'], 'placeholder-bytes');

        $product = $this->product('GRC-0001', 'grocery', null);

        $first = (new DemoImageSeeder)->seed();
        $this->assertSame($entry['image_path'], $product->fresh()->image);
        $this->assertGreaterThanOrEqual(1, $first['applied']);

        // Re-running is idempotent: the image stays the same.
        $second = (new DemoImageSeeder)->seed();
        $this->assertSame($entry['image_path'], $product->fresh()->image);
        $this->assertGreaterThanOrEqual(1, $second['applied']);
    }

    public function test_user_uploaded_product_image_is_never_overwritten(): void
    {
        Storage::fake('public');
        $entry = $this->manifestEntry('GRC-0002');
        Storage::disk('public')->put($entry['image_path'], 'placeholder-bytes');

        // Simulates the upload endpoint: products/<random>.jpg at the products root.
        $uploaded = 'products/UserUploadAbC123.jpg';
        Storage::disk('public')->put($uploaded, 'user-photo-bytes');
        $product = $this->product('GRC-0002', 'grocery', $uploaded);

        $stats = (new DemoImageSeeder)->seed();

        $this->assertSame($uploaded, $product->fresh()->image, 'a user-uploaded image must be preserved');
        $this->assertGreaterThanOrEqual(1, $stats['preserved']);
        Storage::disk('public')->assertExists($uploaded);
    }

    public function test_seeded_path_image_is_updated_to_the_manifest_image(): void
    {
        Storage::fake('public');
        $entry = $this->manifestEntry('GRC-0003');
        Storage::disk('public')->put($entry['image_path'], 'placeholder-bytes');

        $oldSeeded = 'products/grocery/GRC-0003-old.jpg';
        Storage::disk('public')->put($oldSeeded, 'old-seeded-bytes');
        $product = $this->product('GRC-0003', 'grocery', $oldSeeded);

        (new DemoImageSeeder)->seed();

        $this->assertSame($entry['image_path'], $product->fresh()->image);
    }

    public function test_products_outside_the_manifest_are_untouched(): void
    {
        Storage::fake('public');
        $product = $this->product('CUSTOM-SKU-999', 'grocery', 'products/keep-me.jpg');

        (new DemoImageSeeder)->seed();

        $this->assertSame('products/keep-me.jpg', $product->fresh()->image);
    }
}
