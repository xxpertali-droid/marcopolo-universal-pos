<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockTransfer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Product soft-delete behaviour.
 *
 * The stock_transfers.product_id foreign key is ON DELETE RESTRICT, so deleting
 * a product that has transfer history used to fail with a MySQL 1451 integrity
 * constraint error. Deleting a product must now be a SOFT delete (deleted_at),
 * so:
 *   - the FK constraint is never hit (the row is not physically removed),
 *   - the product disappears from the product list (Eloquent global scope),
 *   - the product stays visible in stock-transfer history (relation withTrashed).
 */
class ProductSoftDeleteTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin@pds.local', 'phone' => '+1000000002',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function category(): Category
    {
        return Category::create([
            'name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16), 'business_type' => 'retail',
        ]);
    }

    private function branch(): Branch
    {
        return Branch::create(['name' => 'HQ', 'code' => 'HQ1', 'is_active' => true]);
    }

    private function product(): Product
    {
        return Product::create([
            'category_id' => $this->category()->id,
            'name' => 'Widget', 'sku' => 'SKU-WIDGET', 'barcode' => '400000000001',
            'selling_price' => 100, 'purchase_price' => 50,
            'stock_quantity' => 10, 'low_stock_threshold' => 1, 'is_active' => true,
            'business_type' => 'retail',
        ]);
    }

    public function test_deleting_product_with_stock_transfer_reference_soft_deletes(): void
    {
        Setting::set('business_type', 'retail');
        Sanctum::actingAs($this->admin());

        $product = $this->product();

        // A stock transfer references the product. The product_id FK is
        // ON DELETE RESTRICT, so a hard delete would throw a 1451 error.
        StockTransfer::create([
            'product_id' => $product->id,
            'from_branch_id' => null,
            'to_branch_id' => $this->branch()->id,
            'quantity' => 5,
        ]);

        $response = $this->deleteJson('/api/v1/products/'.$product->id);

        $response->assertOk()
            ->assertJson(['success' => true, 'message' => 'Product deleted successfully']);

        // Soft-deleted: the row is NOT physically removed, deleted_at is set.
        $this->assertNotNull($product->fresh()->deleted_at);
        // Hidden from normal queries (global scope), still recoverable.
        $this->assertNull(Product::find($product->id));
        $this->assertNotNull(Product::withTrashed()->find($product->id));
        $this->assertSame($product->id, Product::onlyTrashed()->value('id'));
    }

    public function test_soft_deleted_product_hidden_from_product_list(): void
    {
        Setting::set('business_type', 'retail');
        Sanctum::actingAs($this->admin());

        $product = $this->product();
        $product->delete();

        $response = $this->getJson('/api/v1/products');

        $response->assertOk();
        $this->assertCount(0, $response->json('data'));
    }

    public function test_soft_deleted_product_still_visible_in_stock_transfer_history(): void
    {
        Setting::set('business_type', 'retail');
        Sanctum::actingAs($this->admin());

        $product = $this->product();
        StockTransfer::create([
            'product_id' => $product->id,
            'from_branch_id' => null,
            'to_branch_id' => $this->branch()->id,
            'quantity' => 5,
        ]);

        // Soft delete the product (a hard delete would violate the FK).
        $product->delete();

        $response = $this->getJson('/api/v1/stock-transfers');

        $response->assertOk();
        $items = $response->json('data.items');
        $this->assertCount(1, $items);
        // The product name is still resolved on the historical row.
        $this->assertSame('Widget', $items[0]['product']['name']);
    }
}
