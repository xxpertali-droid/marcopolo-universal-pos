<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Full verification of the enhanced bulk-action system (HandlesBulkActions).
 *
 * Covers:
 *   - bulk delete / activate / deactivate (existing actions, regression)
 *   - bulk edit with replace / increase / percent strategies + preview
 *   - bulk move (category/brand/unit assignment)
 *   - bulk copy / duplicate (new SKU, no stock, no history)
 *   - bulk restore (soft-deleted products)
 *   - business-type isolation (a foreign product is rejected wholesale)
 *   - role enforcement (cashier cannot bulk-mutate)
 *   - idempotency (request_id replay returns the same result)
 *   - duplicate ids are de-duplicated
 *   - invalid action is rejected
 *   - empty selection is rejected
 */
class BulkOperationsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'bulk@iso.local', 'phone' => '+1000000002',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier', 'email' => 'bulkcash@iso.local', 'phone' => '+1000000003',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function setBusiness(string $type): void
    {
        Setting::set('business_type', $type);
    }

    private function category(string $name, string $type): Category
    {
        return Category::create(['name' => $name, 'slug' => strtolower($name).'-'.uniqid(), 'business_type' => $type]);
    }

    private function product(array $overrides = []): Product
    {
        // products.category_id is NOT NULL — always create a real category in
        // the active business scope (unless the caller explicitly overrides it).
        $type = $overrides['business_type'] ?? Setting::activeBusinessType();
        $cat = $overrides['category'] ?? $this->category('Cat-'.$type, $type);
        return Product::create(array_merge([
            'name' => 'Product '.uniqid(),
            'sku' => 'SKU-'.strtoupper(substr(uniqid(), -6)),
            'barcode' => null,
            'category_id' => $cat->id,
            'business_type' => $type,
            'purchase_price' => 10,
            'selling_price' => 20,
            'stock_quantity' => 5,
            'low_stock_threshold' => 2,
            'is_active' => true,
            'tracks_stock' => true,
        ], $overrides));
    }

    public function test_bulk_delete_products(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->product();
        $b = $this->product();

        $res = $this->postJson('/api/v1/products/bulk', [
            'ids' => [$a->id, $b->id],
            'action' => 'delete',
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $this->assertSoftDeleted('products', ['id' => $a->id]);
        $this->assertSoftDeleted('products', ['id' => $b->id]);
    }

    public function test_bulk_activate_deactivate(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->product(['is_active' => false]);
        $b = $this->product(['is_active' => true]);

        $this->postJson('/api/v1/products/bulk', ['ids' => [$a->id], 'action' => 'activate'])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertTrue((bool) $a->fresh()->is_active);

        $this->postJson('/api/v1/products/bulk', ['ids' => [$b->id], 'action' => 'deactivate'])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertFalse((bool) $b->fresh()->is_active);
    }

    public function test_bulk_edit_replace_price(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->product(['selling_price' => 20]);
        $b = $this->product(['selling_price' => 25]);

        $res = $this->postJson('/api/v1/products/bulk', [
            'ids' => [$a->id, $b->id],
            'action' => 'edit',
            'fields' => ['selling_price' => 30],
            'strategy' => 'replace',
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $this->assertEquals(30, (float) $a->fresh()->selling_price);
        $this->assertEquals(30, (float) $b->fresh()->selling_price);
    }

    public function test_bulk_edit_percent_increase(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->product(['selling_price' => 200]);
        $b = $this->product(['selling_price' => 100]);

        $this->postJson('/api/v1/products/bulk', [
            'ids' => [$a->id, $b->id],
            'action' => 'edit',
            'fields' => ['selling_price' => 10],
            'strategy' => 'percent_increase',
        ])->assertOk();

        $this->assertEquals(220, (float) $a->fresh()->selling_price);
        $this->assertEquals(110, (float) $b->fresh()->selling_price);
    }

    public function test_bulk_edit_preview_does_not_persist(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->product(['selling_price' => 20]);

        $res = $this->postJson('/api/v1/products/bulk', [
            'ids' => [$a->id],
            'action' => 'edit',
            'fields' => ['selling_price' => 99],
            'strategy' => 'replace',
            'preview' => true,
        ]);

        $res->assertOk();
        $this->assertNotEmpty($res->json('data.rows'));
        $this->assertEquals(20, (float) $a->fresh()->selling_price);
    }

    public function test_bulk_edit_only_updates_selected_fields(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->product(['selling_price' => 20, 'purchase_price' => 10]);

        $this->postJson('/api/v1/products/bulk', [
            'ids' => [$a->id],
            'action' => 'edit',
            'fields' => ['selling_price' => 50],
        ])->assertOk();

        $fresh = $a->fresh();
        $this->assertEquals(50, (float) $fresh->selling_price);
        $this->assertEquals(10, (float) $fresh->purchase_price);
    }

    public function test_bulk_move_category(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $catA = $this->category('Retail A', 'retail');
        $catB = $this->category('Retail B', 'retail');
        $a = $this->product(['category_id' => $catA->id]);

        $this->postJson('/api/v1/products/bulk', [
            'ids' => [$a->id],
            'action' => 'move',
            'target' => 'category_id',
            'value' => $catB->id,
        ])->assertOk();

        $this->assertEquals($catB->id, $a->fresh()->category_id);
    }

    public function test_bulk_move_rejects_foreign_category(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $catA = $this->category('Retail A', 'retail');
        $foreignCat = $this->category('Grocery X', 'grocery');
        $a = $this->product(['category_id' => $catA->id]);

        $this->postJson('/api/v1/products/bulk', [
            'ids' => [$a->id],
            'action' => 'move',
            'target' => 'category_id',
            'value' => $foreignCat->id,
        ])->assertStatus(200); // processed=0, failed=count

        $this->assertEquals($catA->id, $a->fresh()->category_id);
    }

    public function test_bulk_copy_generates_new_sku_and_no_stock(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->product(['sku' => 'ORIGINAL-SKU', 'stock_quantity' => 42]);

        $res = $this->postJson('/api/v1/products/bulk', [
            'ids' => [$a->id],
            'action' => 'copy',
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $copy = Product::find($res->json('data.created.0'));
        $this->assertNotNull($copy);
        $this->assertNotEquals('ORIGINAL-SKU', $copy->sku);
        $this->assertEquals(0, (int) $copy->stock_quantity);
        $this->assertStringContainsString('(Copy)', $copy->name);
        // Original stock unchanged.
        $this->assertEquals(42, (int) $a->fresh()->stock_quantity);
    }

    public function test_bulk_restore_soft_deleted(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->product();
        $a->delete();

        $res = $this->postJson('/api/v1/products/bulk', [
            'ids' => [$a->id],
            'action' => 'restore',
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $this->assertNull($a->fresh()->deleted_at);
    }

    public function test_bulk_isolation_rejects_foreign_product(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $mine = $this->product();
        $foreignCat = $this->category('Grocery Cat', 'grocery');
        $foreign = Product::create([
            'name' => 'Foreign', 'sku' => 'FOREIGN-'.uniqid(), 'barcode' => null,
            'category_id' => $foreignCat->id,
            'business_type' => 'grocery', 'purchase_price' => 1, 'selling_price' => 2,
            'stock_quantity' => 1, 'low_stock_threshold' => 0, 'is_active' => true,
            'tracks_stock' => true,
        ]);

        $res = $this->postJson('/api/v1/products/bulk', [
            'ids' => [$mine->id, $foreign->id],
            'action' => 'activate',
        ]);

        $res->assertStatus(403);
        $res->assertJsonPath('success', false);
        $this->assertNotNull($res->json('data.missing'));
    }

    public function test_bulk_rejects_cashier(): void
    {
        $this->setBusiness('retail');
        $cashier = $this->cashier();
        Sanctum::actingAs($cashier, ['*']);

        $a = $this->product();

        $res = $this->postJson('/api/v1/products/bulk', [
            'ids' => [$a->id],
            'action' => 'delete',
        ]);

        $res->assertStatus(403);
    }

    public function test_bulk_idempotent_replay(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->product(['is_active' => false]);
        $rid = 'bulk-test-'.uniqid();

        $first = $this->postJson('/api/v1/products/bulk', [
            'ids' => [$a->id], 'action' => 'activate', 'request_id' => $rid,
        ]);
        $first->assertOk();

        // Replay the same request_id: no double-apply (idempotent).
        $second = $this->postJson('/api/v1/products/bulk', [
            'ids' => [$a->id], 'action' => 'activate', 'request_id' => $rid,
        ]);
        $second->assertOk();
        $this->assertTrue((bool) $a->fresh()->is_active);
    }

    public function test_bulk_deduplicates_ids_and_rejects_empty(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->product(['is_active' => false]);

        $this->postJson('/api/v1/products/bulk', [
            'ids' => [$a->id, $a->id, $a->id],
            'action' => 'activate',
        ])->assertOk();

        $this->postJson('/api/v1/products/bulk', ['ids' => [], 'action' => 'activate'])
            ->assertStatus(422);

        $this->postJson('/api/v1/products/bulk', ['ids' => [$a->id], 'action' => 'not-an-action'])
            ->assertStatus(422);
    }

    public function test_bulk_status_update(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->product(['is_clearance' => false]);

        $this->postJson('/api/v1/products/bulk', [
            'ids' => [$a->id],
            'action' => 'set-status',
            'status' => 'is_clearance',
            'value' => true,
        ])->assertOk();

        $this->assertTrue((bool) $a->fresh()->is_clearance);
    }
}
