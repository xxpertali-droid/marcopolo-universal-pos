<?php

namespace Tests\Feature\Functional;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

/**
 * Phase 3 — Products, categories, inventory, barcode (features 7–10).
 */
class Phase3CatalogInventoryFunctionalTest extends FunctionalTestCase
{
    public function test_product_empty_state_returns_an_empty_list(): void
    {
        $this->asCashier();

        $this->getJson('/api/v1/products')
            ->assertStatus(200)
            ->assertJsonPath('data', []);
    }

    public function test_product_create_edit_delete_persists_through_the_api(): void
    {
        $this->asAdmin();
        $category = $this->makeCategory(['name' => 'Functional Cat']);

        $created = $this->postJson('/api/v1/products', [
            'name' => 'Functional Widget',
            'category_id' => $category->id,
            'sku' => 'FN-WIDGET-'.substr(md5(uniqid('', true)), 0, 6),
            'barcode' => '8901234567890',
            'purchase_price' => 60,
            'selling_price' => 100,
            'stock_quantity' => 25,
            'low_stock_threshold' => 5,
        ])->assertStatus(201);

        $id = $created->json('data.id');
        $this->assertDatabaseHas('products', ['id' => $id, 'name' => 'Functional Widget', 'selling_price' => 100]);

        // Read back.
        $this->getJson("/api/v1/products/{$id}")
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Functional Widget');

        // Edit.
        $this->putJson("/api/v1/products/{$id}", [
            'name' => 'Functional Widget v2',
            'category_id' => $category->id,
            'purchase_price' => 60,
            'selling_price' => 120,
            'stock_quantity' => 25,
        ])->assertStatus(200);

        $this->assertDatabaseHas('products', ['id' => $id, 'name' => 'Functional Widget v2', 'selling_price' => 120]);

        // Delete (soft delete) and confirm it disappears from the list.
        $this->deleteJson("/api/v1/products/{$id}")->assertStatus(200);
        $this->getJson("/api/v1/products/{$id}")->assertStatus(404);
        $this->assertSoftDeleted('products', ['id' => $id]);
    }

    public function test_product_create_rejects_invalid_input(): void
    {
        $this->asAdmin();
        $category = $this->makeCategory();

        $this->postJson('/api/v1/products', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'category_id', 'purchase_price', 'selling_price', 'stock_quantity']);

        $this->postJson('/api/v1/products', [
            'name' => 'Negative Price',
            'category_id' => $category->id,
            'purchase_price' => -1,
            'selling_price' => -5,
            'stock_quantity' => -2,
        ])->assertStatus(422)->assertJsonValidationErrors(['purchase_price', 'selling_price', 'stock_quantity']);

        $this->postJson('/api/v1/products', [
            'name' => 'Bad Category',
            'category_id' => 999999,
            'purchase_price' => 1,
            'selling_price' => 2,
            'stock_quantity' => 1,
        ])->assertStatus(422)->assertJsonValidationErrors('category_id');
    }

    public function test_product_create_rejects_duplicate_sku_and_barcode(): void
    {
        $this->asAdmin();
        $category = $this->makeCategory();
        $existing = $this->makeProduct(['sku' => 'DUP-SKU-1', 'barcode' => '1234567890123']);

        $this->postJson('/api/v1/products', [
            'name' => 'Clone',
            'category_id' => $category->id,
            'sku' => 'DUP-SKU-1',
            'barcode' => '1234567890123',
            'purchase_price' => 1,
            'selling_price' => 2,
            'stock_quantity' => 1,
        ])->assertStatus(422)->assertJsonValidationErrors(['sku', 'barcode']);

        $this->assertSame(1, Product::where('sku', 'DUP-SKU-1')->count());
    }

    public function test_product_missing_resource_returns_404(): void
    {
        $this->asAdmin();

        $this->getJson('/api/v1/products/999999')->assertStatus(404);
        $this->putJson('/api/v1/products/999999', [
            'name' => 'Ghost',
            'category_id' => 1,
            'purchase_price' => 1,
            'selling_price' => 2,
            'stock_quantity' => 1,
        ])->assertStatus(404);
        $this->deleteJson('/api/v1/products/999999')->assertStatus(404);
    }

    public function test_cashier_cannot_create_edit_or_delete_products(): void
    {
        $this->asCashier();
        $product = $this->makeProduct();

        $this->postJson('/api/v1/products', [
            'name' => 'Blocked',
            'category_id' => $product->category_id,
            'purchase_price' => 1,
            'selling_price' => 2,
            'stock_quantity' => 1,
        ])->assertStatus(403);
        $this->putJson("/api/v1/products/{$product->id}", [
            'name' => 'Blocked',
            'category_id' => $product->category_id,
            'purchase_price' => 1,
            'selling_price' => 2,
            'stock_quantity' => 1,
        ])->assertStatus(403);
        $this->deleteJson("/api/v1/products/{$product->id}")->assertStatus(403);
    }

    public function test_categories_crud_validation_and_delete_boundary(): void
    {
        $this->asAdmin();

        // Empty state.
        $this->getJson('/api/v1/categories')->assertStatus(200)->assertJsonPath('data', []);

        // Create.
        $created = $this->postJson('/api/v1/categories', ['name' => 'Functional Drinks'])
            ->assertStatus(201)
            ->assertJsonPath('data.name', 'Functional Drinks')
            ->assertJsonPath('data.business_type', Setting::activeBusinessType());
        $id = $created->json('data.id');

        // Duplicate name is rejected.
        $this->postJson('/api/v1/categories', ['name' => 'Functional Drinks'])
            ->assertStatus(422)->assertJsonValidationErrors('name');

        // Missing name.
        $this->postJson('/api/v1/categories', [])->assertStatus(422)->assertJsonValidationErrors('name');

        // Update.
        $this->putJson("/api/v1/categories/{$id}", ['name' => 'Functional Cold Drinks'])->assertStatus(200);
        $this->assertDatabaseHas('categories', ['id' => $id, 'name' => 'Functional Cold Drinks']);

        // Deleting an empty category succeeds.
        $this->deleteJson("/api/v1/categories/{$id}")->assertStatus(200);
        $this->assertDatabaseMissing('categories', ['id' => $id]);

        // Deleting a category that still has products is refused (409).
        $cat = $this->makeCategory();
        $this->makeProduct(['category_id' => $cat->id]);
        $this->deleteJson("/api/v1/categories/{$cat->id}")->assertStatus(409);
        $this->assertDatabaseHas('categories', ['id' => $cat->id]);
    }

    public function test_category_business_type_accepts_every_vertical(): void
    {
        $this->asAdmin();
        Setting::set('business_type', 'electronics');

        $this->postJson('/api/v1/categories', [
            'name' => 'Electronics Accessories',
            'business_type' => 'electronics',
        ])->assertStatus(201)->assertJsonPath('data.business_type', 'electronics');

        // Another vertical's type is still refused with 403 (ownership rule).
        $this->postJson('/api/v1/categories', [
            'name' => 'Wrong Vertical',
            'business_type' => 'grocery',
        ])->assertStatus(403);
    }

    public function test_cashier_cannot_manage_categories(): void
    {
        $this->asCashier();
        $cat = $this->makeCategory();

        $this->getJson('/api/v1/categories')->assertStatus(200);
        $this->postJson('/api/v1/categories', ['name' => 'Blocked'])->assertStatus(403);
        $this->putJson("/api/v1/categories/{$cat->id}", ['name' => 'Blocked'])->assertStatus(403);
        $this->deleteJson("/api/v1/categories/{$cat->id}")->assertStatus(403);
    }

    public function test_inventory_empty_state_and_low_stock_filters(): void
    {
        $this->asCashier();

        $this->getJson('/api/v1/inventory')
            ->assertStatus(200)
            ->assertJsonPath('data.items', [])
            ->assertJsonPath('data.meta.total', 0);

        $low = $this->makeProduct(['name' => 'Low Item', 'stock_quantity' => 2, 'low_stock_threshold' => 5]);
        $ok = $this->makeProduct(['name' => 'Ok Item', 'stock_quantity' => 50, 'low_stock_threshold' => 5]);

        $lowList = $this->getJson('/api/v1/products/low-stock')->assertStatus(200)->json('data');
        $ids = collect($lowList)->pluck('id')->all();
        $this->assertContains($low->id, $ids);
        $this->assertNotContains($ok->id, $ids);
    }

    public function test_stock_adjustment_boundaries_and_persistence(): void
    {
        $this->asAdmin();
        $product = $this->makeProduct(['stock_quantity' => 10]);

        // Zero change is rejected.
        $this->postJson('/api/v1/stock-adjustments', [
            'product_id' => $product->id,
            'quantity_change' => 0,
            'reason' => 'No-op',
        ])->assertStatus(422)->assertJsonValidationErrors('quantity_change');

        // Reducing below zero is rejected.
        $this->postJson('/api/v1/stock-adjustments', [
            'product_id' => $product->id,
            'quantity_change' => -11,
            'reason' => 'Too much',
        ])->assertStatus(422);
        $this->assertSame(10, (int) $product->fresh()->stock_quantity);

        // Exact-to-zero adjustment is allowed.
        $this->postJson('/api/v1/stock-adjustments', [
            'product_id' => $product->id,
            'quantity_change' => -10,
            'reason' => 'Stocktake',
        ])->assertStatus(201);
        $this->assertSame(0, (int) $product->fresh()->stock_quantity);

        // Positive restock persists and is recorded as a movement.
        $this->postJson('/api/v1/stock-adjustments', [
            'product_id' => $product->id,
            'quantity_change' => 5,
            'reason' => 'Restock',
            'type' => 'restock',
        ])->assertStatus(201);
        $this->assertSame(5, (int) $product->fresh()->stock_quantity);
        $this->assertDatabaseHas('stock_adjustments', [
            'product_id' => $product->id,
            'type' => 'restock',
            'quantity_change' => 5,
        ]);
    }

    public function test_barcode_lookup_detect_and_validation(): void
    {
        $this->asCashier();
        $product = $this->makeProduct(['barcode' => '4006381333931']);

        // Known barcode resolves to the product.
        $this->getJson('/api/v1/barcode/lookup?code=4006381333931')
            ->assertStatus(200)
            ->assertJsonPath('data.found', true)
            ->assertJsonPath('data.product.id', $product->id);

        // Unknown barcode is a clean 200 "not found" (never a 500).
        $this->getJson('/api/v1/barcode/lookup?code=0000000000000')
            ->assertStatus(200)
            ->assertJsonPath('data.found', false);

        // Missing code is a validation error.
        $this->getJson('/api/v1/barcode/lookup')
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');

        // POST variant works too.
        $this->postJson('/api/v1/barcode/lookup', ['code' => '4006381333931'])
            ->assertStatus(200)
            ->assertJsonPath('data.found', true);

        // Format detection: valid EAN-13 check digit vs invalid.
        $this->getJson('/api/v1/barcode/detect?code=4006381333931')
            ->assertStatus(200)
            ->assertJsonPath('data.format', 'EAN-13')
            ->assertJsonPath('data.valid_ean', true);

        $this->getJson('/api/v1/barcode/detect?code=4006381333932')
            ->assertStatus(200)
            ->assertJsonPath('data.valid_ean', false);
    }

    public function test_product_list_is_persisted_in_the_database(): void
    {
        $this->asAdmin();
        $this->makeProduct(['name' => 'Persisted Item', 'sku' => 'PERSIST-1']);

        $this->getJson('/api/v1/products?q=Persisted')
            ->assertStatus(200)
            ->assertJsonPath('data.0.sku', 'PERSIST-1');

        $this->assertSame(1, DB::table('products')->where('sku', 'PERSIST-1')->count());
    }
}
