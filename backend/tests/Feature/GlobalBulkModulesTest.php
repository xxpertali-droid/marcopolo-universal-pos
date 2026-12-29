<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Deal;
use App\Models\KitchenStation;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\RestaurantTable;
use App\Models\Rider;
use App\Models\Salesman;
use App\Models\Setting;
use App\Models\StockCount;
use App\Models\Supplier;
use App\Models\SupplierGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Verification of the global bulk-selection rollout: bulk endpoints added to
 * the previously-unwired management modules (customers, suppliers, deals,
 * categories, tables, kitchen stations, riders, salesmen, quotations, stock
 * counts) plus the shared generic bulk-edit engine.
 *
 * Every endpoint must:
 *   - scope ids to the active business type (cross-business id => 403),
 *   - reject unknown actions (422),
 *   - reject unknown bulk-edit fields,
 *   - preserve unselected fields,
 *   - reject a foreign-key target from another business,
 *   - report per-record results (processed / skipped / errors).
 */
class GlobalBulkModulesTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'gbulk@local', 'phone' => '+1000000010',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function setBusiness(string $type): void
    {
        Setting::set('business_type', $type);
    }

    private function category(string $name, string $type): Category
    {
        return Category::create(['name' => $name, 'slug' => strtolower($name).'-'.substr(md5(uniqid('', true)), 0, 12), 'business_type' => $type]);
    }

    private function product(string $name, string $type): Product
    {
        $cat = $this->category('Cat-'.$type.'-'.substr(md5(uniqid('', true)), 0, 6), $type);

        return Product::create([
            'category_id' => $cat->id,
            'name' => $name,
            'sku' => 'SKU-'.strtoupper(substr(md5(uniqid('', true)), 0, 12)),
            'selling_price' => 100, 'purchase_price' => 50,
            'stock_quantity' => 10, 'low_stock_threshold' => 1, 'is_active' => true,
            'business_type' => $type,
        ]);
    }

    // ---- Customers ---------------------------------------------------------

    public function test_bulk_customers_edit_preserves_other_fields(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('retail');

        $g = CustomerGroup::create(['name' => 'VIP', 'code' => 'VIP-'.uniqid(), 'is_active' => true]);
        $c = Customer::create(['name' => 'Bulk Buyer', 'phone' => '+1000000011', 'business_type' => 'retail', 'address' => 'Keep me']);

        $this->postJson('/api/v1/customers/bulk', [
            'ids' => [$c->id],
            'action' => 'edit',
            'fields' => ['group_id' => $g->id, 'credit_limit' => 5000],
        ])->assertOk()->assertJsonPath('success', true);

        $fresh = $c->fresh();
        $this->assertSame($g->id, $fresh->group_id);
        $this->assertEquals(5000, (float) $fresh->credit_limit);
        // Unselected field untouched.
        $this->assertSame('Keep me', $fresh->address);
    }

    public function test_bulk_customers_activate_deactivate(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('retail');

        $c = Customer::create(['name' => 'Toggle Me', 'phone' => '+1000000012', 'business_type' => 'retail', 'is_active' => false]);

        $this->postJson('/api/v1/customers/bulk', ['ids' => [$c->id], 'action' => 'activate'])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertTrue((bool) $c->fresh()->is_active);

        $this->postJson('/api/v1/customers/bulk', ['ids' => [$c->id], 'action' => 'deactivate'])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertFalse((bool) $c->fresh()->is_active);
    }

    public function test_bulk_customers_rejects_foreign_business_id(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('retail');

        $own = Customer::create(['name' => 'Own', 'phone' => '+1000000013', 'business_type' => 'retail']);
        $foreign = Customer::create(['name' => 'Foreign', 'phone' => '+1000000014', 'business_type' => 'grocery']);

        $this->postJson('/api/v1/customers/bulk', ['ids' => [$own->id, $foreign->id], 'action' => 'delete'])
            ->assertStatus(403)->assertJsonPath('success', false);

        $this->assertNotNull($own->fresh());
        $this->assertNotNull($foreign->fresh());
    }

    public function test_bulk_customers_rejects_unknown_field(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('retail');
        $c = Customer::create(['name' => 'Field Test', 'phone' => '+1000000015', 'business_type' => 'retail']);

        $res = $this->postJson('/api/v1/customers/bulk', [
            'ids' => [$c->id], 'action' => 'edit', 'fields' => ['hacked_column' => 'x'],
        ]);

        $res->assertOk()->assertJsonPath('data.failed', 1);
        $this->assertNotEmpty($res->json('data.errors'));
    }

    // ---- Suppliers ---------------------------------------------------------

    public function test_bulk_suppliers_activate_and_edit_group(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('wholesale');

        $g = SupplierGroup::create(['name' => 'Distributor', 'code' => 'DIST-'.uniqid(), 'is_active' => true]);
        $s = Supplier::create(['name' => 'Sup', 'phone' => '+1000000016', 'business_type' => 'wholesale', 'is_active' => false]);

        $this->postJson('/api/v1/suppliers/bulk', [
            'ids' => [$s->id], 'action' => 'edit', 'fields' => ['group_id' => $g->id],
        ])->assertOk();

        $fresh = $s->fresh();
        $this->assertSame($g->id, $fresh->group_id);

        $this->postJson('/api/v1/suppliers/bulk', ['ids' => [$s->id], 'action' => 'activate'])->assertOk();
        $this->assertTrue((bool) $s->fresh()->is_active);
    }

    // ---- Deals -------------------------------------------------------------

    public function test_bulk_deals_edit_price_preserves_name(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');

        $d = Deal::create(['name' => 'Combo X', 'price' => 500, 'business_type' => 'restaurant', 'is_active' => true]);

        $this->postJson('/api/v1/deals/bulk', [
            'ids' => [$d->id], 'action' => 'edit', 'fields' => ['price' => 650],
        ])->assertOk()->assertJsonPath('success', true);

        $fresh = $d->fresh();
        $this->assertEquals(650, (float) $fresh->price);
        $this->assertSame('Combo X', $fresh->name);
    }

    // ---- Categories --------------------------------------------------------

    public function test_bulk_categories_edit_description(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('retail');
        $cat = $this->category('BulkCat', 'retail');

        $this->postJson('/api/v1/categories/bulk', [
            'ids' => [$cat->id], 'action' => 'edit', 'fields' => ['description' => 'Updated desc'],
        ])->assertOk();

        $this->assertSame('Updated desc', $cat->fresh()->description);
    }

    // ---- Restaurant tables -------------------------------------------------

    public function test_bulk_tables_edit_capacity_and_delete(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');

        $t = RestaurantTable::create(['name' => 'T1', 'code' => 'T1-'.uniqid(), 'capacity' => 2, 'status' => 'available', 'is_active' => true]);

        $this->postJson('/api/v1/restaurant-tables/bulk', [
            'ids' => [$t->id], 'action' => 'edit', 'fields' => ['capacity' => 6, 'status' => 'reserved'],
        ])->assertOk();

        $fresh = $t->fresh();
        $this->assertSame(6, (int) $fresh->capacity);
        $this->assertSame('reserved', $fresh->status);

        $this->postJson('/api/v1/restaurant-tables/bulk', ['ids' => [$t->id], 'action' => 'delete'])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertNull($t->fresh());
    }

    // ---- Kitchen stations --------------------------------------------------

    public function test_bulk_kitchen_stations_deactivate(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');

        $s = KitchenStation::create(['name' => 'Grill', 'business_type' => 'restaurant', 'is_active' => true, 'sort_order' => 1]);

        $this->postJson('/api/v1/kitchen/stations/bulk', ['ids' => [$s->id], 'action' => 'deactivate'])
            ->assertOk()->assertJsonPath('success', true);

        $this->assertFalse((bool) $s->fresh()->is_active);
    }

    // ---- Riders ------------------------------------------------------------

    public function test_bulk_riders_edit_and_deactivate(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');

        $r = Rider::create(['name' => 'Ali', 'business_type' => 'restaurant', 'status' => 'available', 'is_active' => true]);

        $this->postJson('/api/v1/riders/bulk', [
            'ids' => [$r->id], 'action' => 'edit', 'fields' => ['status' => 'offline', 'vehicle_type' => 'motorcycle'],
        ])->assertOk();

        $fresh = $r->fresh();
        $this->assertSame('offline', $fresh->status);
        $this->assertSame('motorcycle', $fresh->vehicle_type);

        $this->postJson('/api/v1/riders/bulk', ['ids' => [$r->id], 'action' => 'deactivate'])->assertOk();
        $this->assertFalse((bool) $r->fresh()->is_active);
    }

    // ---- Wholesale salesmen ------------------------------------------------

    public function test_bulk_salesmen_edit_commission(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('wholesale');

        $s = Salesman::create(['name' => 'Rep', 'business_type' => 'wholesale', 'commission_percent' => 5, 'is_active' => true]);

        $this->postJson('/api/v1/wholesale/salesmen/bulk', [
            'ids' => [$s->id], 'action' => 'edit', 'fields' => ['commission_percent' => 7.5],
        ])->assertOk();

        $this->assertEquals(7.5, (float) $s->fresh()->commission_percent);
    }

    // ---- Quotations --------------------------------------------------------

    public function test_bulk_quotations_skips_converted_on_delete(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('retail');

        $draft = Quotation::create([
            'quotation_number' => 'Q-'.uniqid(), 'business_type' => 'retail',
            'items' => [], 'subtotal' => 100, 'discount_amount' => 0, 'tax' => 0, 'total' => 100,
            'status' => 'draft',
        ]);
        $converted = Quotation::create([
            'quotation_number' => 'Q-'.uniqid(), 'business_type' => 'retail',
            'items' => [], 'subtotal' => 100, 'discount_amount' => 0, 'tax' => 0, 'total' => 100,
            'status' => 'converted',
        ]);

        $res = $this->postJson('/api/v1/quotations/bulk', [
            'ids' => [$draft->id, $converted->id], 'action' => 'delete',
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $this->assertSame(1, $res->json('data.processed'));
        $this->assertCount(1, $res->json('data.skipped'));
        $this->assertNull($draft->fresh());
        $this->assertNotNull($converted->fresh());
    }

    public function test_bulk_quotations_set_status(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('retail');

        $q = Quotation::create([
            'quotation_number' => 'Q-'.uniqid(), 'business_type' => 'retail',
            'items' => [], 'subtotal' => 100, 'discount_amount' => 0, 'tax' => 0, 'total' => 100,
            'status' => 'draft',
        ]);

        $this->postJson('/api/v1/quotations/bulk', [
            'ids' => [$q->id], 'action' => 'set-status', 'status' => 'accepted',
        ])->assertOk()->assertJsonPath('success', true);

        $this->assertSame('accepted', $q->fresh()->status);
    }

    // ---- Stock counts ------------------------------------------------------

    public function test_bulk_stock_counts_skips_completed(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('retail');

        $product = $this->product('Count Me', 'retail');
        $open = StockCount::create(['status' => 'open', 'started_at' => now()]);
        $done = StockCount::create(['status' => 'completed', 'started_at' => now(), 'completed_at' => now()]);
        $open->items()->create(['product_id' => $product->id, 'system_quantity' => 5, 'counted_quantity' => 5, 'variance' => 0]);
        $done->items()->create(['product_id' => $product->id, 'system_quantity' => 5, 'counted_quantity' => 5, 'variance' => 0]);

        $res = $this->postJson('/api/v1/stock-counts/bulk', [
            'ids' => [$open->id, $done->id], 'action' => 'delete',
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $this->assertSame(1, $res->json('data.processed'));
        $this->assertCount(1, $res->json('data.skipped'));
    }

    // ---- Shared engine: unknown action + preview ---------------------------

    public function test_unknown_action_is_rejected(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('retail');

        $c = Customer::create(['name' => 'Action Test', 'phone' => '+1000000017', 'business_type' => 'retail']);

        $this->postJson('/api/v1/customers/bulk', ['ids' => [$c->id], 'action' => 'explode'])
            ->assertStatus(422)->assertJsonPath('success', false);
    }

    public function test_bulk_edit_preview_does_not_write(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');

        $d = Deal::create(['name' => 'Preview Deal', 'price' => 300, 'business_type' => 'restaurant', 'is_active' => true]);

        $res = $this->postJson('/api/v1/deals/bulk', [
            'ids' => [$d->id], 'action' => 'edit', 'fields' => ['price' => 999], 'preview' => true,
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $this->assertSame(300, (int) $d->fresh()->price, 'Preview must not write.');
        $this->assertNotEmpty($res->json('data.rows'));
    }
}
