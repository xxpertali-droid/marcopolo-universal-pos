<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductImportExportTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@imp.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function category(string $name): Category
    {
        return Category::create(['name' => $name, 'slug' => strtolower($name).'-'.substr(md5(uniqid('', true)), 0, 16)]);
    }

    private function product(string $name, float $price = 10.00, ?string $sku = null): Product
    {
        return Product::create([
            'category_id' => $this->category('Cat')->id,
            'name' => $name, 'sku' => $sku ?: 'SKU-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => $price, 'purchase_price' => 3,
            'stock_quantity' => 50, 'low_stock_threshold' => 1, 'is_active' => true,
        ]);
    }

    public function test_admin_can_export_products_as_csv(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->product('Export Me', 12.50);

        $r = $this->getJson('/api/v1/products/export');
        $r->assertStatus(200);
        $this->assertSame(1, $r->json('data.count'));
        $this->assertStringContainsString('name,sku,barcode', $r->json('data.csv'));
        $this->assertStringContainsString('Export Me', $r->json('data.csv'));
        $this->assertStringContainsString('.csv', $r->json('data.filename'));
    }

    public function test_super_owner_can_export_products_as_csv(): void
    {
        Sanctum::actingAs($this->user('super_owner'));
        $this->product('Owner Export', 7.00);

        $r = $this->getJson('/api/v1/products/export');
        $r->assertStatus(200);
        $this->assertSame(1, $r->json('data.count'));
        $this->assertStringContainsString('Owner Export', $r->json('data.csv'));
    }

    public function test_cashier_cannot_export_products(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $this->getJson('/api/v1/products/export')->assertStatus(403);
    }

    public function test_staff_cannot_export_products(): void
    {
        Sanctum::actingAs($this->user('staff'));
        $this->getJson('/api/v1/products/export')->assertStatus(403);
    }

    public function test_unauthenticated_cannot_export_products(): void
    {
        $this->getJson('/api/v1/products/export')->assertStatus(401);
    }

    public function test_admin_can_import_products_from_rows(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->category('Drinks');

        $r = $this->postJson('/api/v1/products/import', [
            'rows' => [
                ['name' => 'Cola', 'category' => 'Drinks', 'purchase_price' => 40, 'selling_price' => 60, 'stock_quantity' => 20, 'sku' => 'COLA-1', 'barcode' => '123456'],
                ['name' => 'Juice', 'category' => 'Drinks', 'purchase_price' => 25, 'selling_price' => 40, 'stock_quantity' => 10, 'sku' => 'JUC-1'],
            ],
        ]);
        $r->assertStatus(200);
        $this->assertSame(2, $r->json('data.created'));
        $this->assertSame(0, $r->json('data.failed'));

        $cola = Product::where('sku', 'COLA-1')->first();
        $this->assertNotNull($cola);
        $this->assertSame(20, (int) $cola->stock_quantity);
        $this->assertSame('123456', $cola->barcode);
        // Initial stock is recorded through the real stock-adjustment history.
        $this->assertSame(20, (int) StockAdjustment::where('product_id', $cola->id)->where('type', 'initial')->sum('quantity_change'));
    }

    public function test_import_updates_existing_by_sku_and_records_stock_delta(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->category('Drinks');
        $existing = $this->product('Cola', 55.00, 'COLA-1');

        $r = $this->postJson('/api/v1/products/import', [
            'rows' => [
                ['name' => 'Cola', 'category' => 'Drinks', 'purchase_price' => 40, 'selling_price' => 62, 'stock_quantity' => 70, 'sku' => 'COLA-1'],
            ],
        ]);
        $r->assertStatus(200);
        $this->assertSame(0, $r->json('data.created'));
        $this->assertSame(1, $r->json('data.updated'));

        $existing->refresh();
        $this->assertSame(62.0, (float) $existing->selling_price);
        $this->assertSame(70, (int) $existing->stock_quantity);
        // Delta 70 - 50 = +20 recorded as a restock.
        $this->assertSame(20, (int) StockAdjustment::where('product_id', $existing->id)->where('type', 'restock')->sum('quantity_change'));
    }

    public function test_import_reports_per_row_errors(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->category('Drinks');

        $r = $this->postJson('/api/v1/products/import', [
            'rows' => [
                ['category' => 'Drinks', 'purchase_price' => 5, 'selling_price' => 9],          // no name
                ['name' => 'BadCat', 'category' => 'Nope', 'purchase_price' => 5, 'selling_price' => 9], // unknown category
            ],
        ]);
        $r->assertStatus(200);
        $this->assertSame(0, $r->json('data.created'));
        $this->assertSame(2, $r->json('data.failed'));
        $this->assertCount(2, $r->json('data.errors'));
        $this->assertStringContainsString('name is required', $r->json('data.errors.0.message'));
    }

    public function test_import_accepts_a_csv_file_upload(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->category('Drinks');

        $csv = "name,sku,barcode,category,description,emoji,purchase_price,selling_price,stock_quantity,low_stock_threshold,expiry_date,is_active\n".
            "Cola,COLA-1,123456,Drinks,,🍹,40,60,20,5,,1\n";

        $file = UploadedFile::fake()->createWithContent('products.csv', $csv);
        $r = $this->post('/api/v1/products/import', ['file' => $file]);
        $r->assertStatus(200);
        $this->assertSame(1, $r->json('data.created'));
        $this->assertNotNull(Product::where('sku', 'COLA-1')->first());
    }

    /**
     * M4: a CSV field wrapped in double quotes and containing a comma (e.g. a
     * description like "Soda, 500ml") must be parsed as ONE field, not split.
     * str_getcsv handles RFC-4180 quoting; the regression proves the import
     * does not mangle or mis-align a quoted comma.
     */
    public function test_import_parses_quoted_csv_fields_with_commas(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->category('Drinks');

        $csv = "name,sku,barcode,category,description,emoji,purchase_price,selling_price,stock_quantity,low_stock_threshold,expiry_date,is_active\n".
            "\"Soda, 500ml\",COLA-2,654321,Drinks,\"A fizzy drink, 500ml\",🥤,40,60,20,5,,1\n";

        $file = UploadedFile::fake()->createWithContent('products.csv', $csv);
        $r = $this->post('/api/v1/products/import', ['file' => $file]);
        $r->assertStatus(200);
        $this->assertSame(1, $r->json('data.created'));
        $this->assertSame(0, $r->json('data.failed'));

        $p = Product::where('sku', 'COLA-2')->first();
        $this->assertNotNull($p);
        $this->assertSame('Soda, 500ml', $p->name);
        $this->assertSame('A fizzy drink, 500ml', $p->description);
    }

    /**
     * M4: an oversized CSV upload is refused BEFORE it is read (file validation
     * bound — a 5 MB cap). A 6 MB file must be rejected with a validation error
     * rather than being parsed into memory.
     */
    public function test_import_rejects_oversized_csv_file(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->category('Drinks');

        // 6 MB > the 5120 KB (5 MB) validation cap.
        $big = UploadedFile::fake()->createWithContent('products.csv', str_repeat('x', 6 * 1024 * 1024));
        $r = $this->post('/api/v1/products/import', ['file' => $big]);
        $r->assertStatus(422);
        $this->assertSame(0, Product::count());
    }

    public function test_import_rejects_non_csv_file_type(): void
    {
        Sanctum::actingAs($this->user('admin'));

        // A non-CSV upload (e.g. an executable/script disguised as .txt) must be
        // rejected by the mimes bound — not parsed as a product file.
        $bad = UploadedFile::fake()->createWithContent('products.php', '<?php echo "evil";');
        $r = $this->post('/api/v1/products/import', ['file' => $bad]);
        $r->assertStatus(422);
        $this->assertSame(0, Product::count());
    }

    public function test_cashier_cannot_import(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/products/import', ['rows' => []])->assertStatus(403);
    }

    public function test_unauthenticated_cannot_import(): void
    {
        $this->postJson('/api/v1/products/import', ['rows' => []])->assertStatus(401);
    }
}
