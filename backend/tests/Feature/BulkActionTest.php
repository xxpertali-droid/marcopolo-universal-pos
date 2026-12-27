<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\ModifierGroup;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * End-to-end verification of the shared HandlesBulkActions trait.
 *
 * The trait is the single bulk-enforcement layer: every bulk endpoint must
 * reject ids that do not belong to the ACTIVE business type, reject unsupported
 * action strings, and apply only whitelisted actions. These tests exercise the
 * products / customers / suppliers / deals / modifier groups / categories /
 * users / branches endpoints to prove the trait behaves identically everywhere.
 */
class BulkActionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin@bulk.local', 'phone' => '+1000000000',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function setBusiness(string $type): void
    {
        Setting::set('business_type', $type);
    }

    private function category(string $name, string $type): Category
    {
        return Category::create(['name' => $name, 'slug' => strtolower($name).'-'.substr(md5(uniqid('', true)), 0, 16), 'business_type' => $type]);
    }

    private function product(string $name, string $type): Product
    {
        $cat = $this->category('Cat-'.$type, $type);

        return Product::create([
            'category_id' => $cat->id,
            'name' => $name,
            'sku' => 'SKU-'.strtoupper(substr($type, 0, 3)).substr(md5(uniqid()), 0, 16),
            'selling_price' => 100, 'purchase_price' => 50,
            'stock_quantity' => 10, 'low_stock_threshold' => 1, 'is_active' => true,
            'business_type' => $type,
        ]);
    }

    public function test_bulk_delete_products_scoped_to_active_business(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');

        $own = $this->product('Bulk Burger', 'restaurant');
        $foreign = $this->product('Foreign Retail', 'retail');

        $r = $this->postJson('/api/v1/products/bulk', [
            'ids' => [$own->id],
            'action' => 'delete',
        ]);

        $r->assertStatus(200)->assertJsonPath('success', true);
        $this->assertSoftDeleted('products', ['id' => $own->id]);
        // Foreign product untouched.
        $this->assertNotNull($foreign->fresh());
    }

    public function test_bulk_delete_rejects_foreign_business_ids(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');

        $own = $this->product('Bulk Burger', 'restaurant');
        $foreign = $this->product('Foreign Retail', 'retail');

        $r = $this->postJson('/api/v1/products/bulk', [
            'ids' => [$own->id, $foreign->id],
            'action' => 'delete',
        ]);

        $r->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['data' => ['missing']]);

        // Nothing processed — the whole request is rejected.
        $this->assertNotNull($own->fresh());
        $this->assertNotNull($foreign->fresh());
    }

    public function test_bulk_activate_deactivate_products(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');

        $p1 = $this->product('Bulk Burger', 'restaurant');
        $p2 = $this->product('Bulk Pizza', 'restaurant');
        $p1->update(['is_active' => false]);
        $p2->update(['is_active' => false]);

        $this->postJson('/api/v1/products/bulk', ['ids' => [$p1->id, $p2->id], 'action' => 'activate'])
            ->assertStatus(200)->assertJsonPath('success', true);

        $this->assertTrue((bool) $p1->fresh()->is_active);
        $this->assertTrue((bool) $p2->fresh()->is_active);

        $this->postJson('/api/v1/products/bulk', ['ids' => [$p1->id, $p2->id], 'action' => 'deactivate'])
            ->assertStatus(200)->assertJsonPath('success', true);

        $this->assertFalse((bool) $p1->fresh()->is_active);
        $this->assertFalse((bool) $p2->fresh()->is_active);
    }

    public function test_bulk_rejects_unsupported_action(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');

        $p = $this->product('Bulk Burger', 'restaurant');

        $this->postJson('/api/v1/products/bulk', ['ids' => [$p->id], 'action' => 'truncate_all'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_bulk_requires_ids(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');

        $this->postJson('/api/v1/products/bulk', ['ids' => [], 'action' => 'delete'])
            ->assertStatus(422);
    }

    public function test_bulk_customers_delete_scoped(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('retail');

        $c1 = Customer::create(['name' => 'Bulk Buyer', 'phone' => '+1000000001', 'business_type' => 'retail']);
        $c2 = Customer::create(['name' => 'Foreign Buyer', 'phone' => '+1000000002', 'business_type' => 'grocery']);

        $this->postJson('/api/v1/customers/bulk', ['ids' => [$c1->id, $c2->id], 'action' => 'delete'])
            ->assertStatus(403);

        $this->assertNotNull($c1->fresh());
        $this->assertNotNull($c2->fresh());

        $this->postJson('/api/v1/customers/bulk', ['ids' => [$c1->id], 'action' => 'delete'])
            ->assertStatus(200)->assertJsonPath('success', true);

        $this->assertNull($c1->fresh());
    }

    public function test_bulk_suppliers_delete_scoped(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('wholesale');

        $s1 = Supplier::create(['name' => 'Bulk Supplier', 'phone' => '+1000000003', 'business_type' => 'wholesale']);
        $s2 = Supplier::create(['name' => 'Foreign Supplier', 'phone' => '+1000000004', 'business_type' => 'grocery']);

        $this->postJson('/api/v1/suppliers/bulk', ['ids' => [$s1->id, $s2->id], 'action' => 'delete'])
            ->assertStatus(403);

        $this->postJson('/api/v1/suppliers/bulk', ['ids' => [$s1->id], 'action' => 'delete'])
            ->assertStatus(200)->assertJsonPath('success', true);

        $this->assertNull($s1->fresh());
        $this->assertNotNull($s2->fresh());
    }

    public function test_bulk_deals_activate_deactivate_delete(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');

        $d1 = Deal::create(['name' => 'Combo', 'price' => 500, 'is_active' => false, 'business_type' => 'restaurant']);
        $d2 = Deal::create(['name' => 'Foreign Combo', 'price' => 400, 'is_active' => false, 'business_type' => 'bakery']);

        $this->postJson('/api/v1/deals/bulk', ['ids' => [$d1->id, $d2->id], 'action' => 'activate'])
            ->assertStatus(403);

        $this->postJson('/api/v1/deals/bulk', ['ids' => [$d1->id], 'action' => 'activate'])
            ->assertStatus(200)->assertJsonPath('success', true);
        $this->assertTrue((bool) $d1->fresh()->is_active);

        $this->postJson('/api/v1/deals/bulk', ['ids' => [$d1->id], 'action' => 'deactivate'])
            ->assertStatus(200);
        $this->assertFalse((bool) $d1->fresh()->is_active);

        $this->postJson('/api/v1/deals/bulk', ['ids' => [$d1->id], 'action' => 'delete'])
            ->assertStatus(200)->assertJsonPath('success', true);
        $this->assertNull($d1->fresh());
    }

    public function test_bulk_modifier_groups_activate_deactivate_delete(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('restaurant');

        $g1 = ModifierGroup::create(['name' => 'Toppings', 'is_active' => true, 'business_type' => 'restaurant']);
        $g2 = ModifierGroup::create(['name' => 'Foreign Group', 'is_active' => true, 'business_type' => 'bakery']);

        $this->postJson('/api/v1/modifiers/groups/bulk', ['ids' => [$g1->id, $g2->id], 'action' => 'delete'])
            ->assertStatus(403);
        $this->assertNotNull($g1->fresh());

        $this->postJson('/api/v1/modifiers/groups/bulk', ['ids' => [$g1->id], 'action' => 'deactivate'])
            ->assertStatus(200);
        $this->assertFalse((bool) $g1->fresh()->is_active);

        $this->postJson('/api/v1/modifiers/groups/bulk', ['ids' => [$g1->id], 'action' => 'delete'])
            ->assertStatus(200);
        $this->assertNull($g1->fresh());
    }

    public function test_bulk_categories_delete_skips_products(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('grocery');

        $cat = $this->category('Bulk Cat', 'grocery');
        $product = $this->product('Bulk Item', 'grocery');
        $product->update(['category_id' => $cat->id]);

        $this->postJson('/api/v1/categories/bulk', ['ids' => [$cat->id], 'action' => 'delete'])
            ->assertStatus(200);

        // Category with products is preserved (soft guard), not silently deleted.
        $this->assertNotNull($cat->fresh());
    }

    public function test_bulk_users_activate_deactivate_no_delete(): void
    {
        Sanctum::actingAs($admin = $this->admin());
        $this->setBusiness('retail');

        $u1 = $admin;
        $u2 = User::create([
            'name' => 'Cashier', 'email' => 'cashier@bulk.local', 'phone' => '+1000000005',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'inactive',
        ]);

        $this->postJson('/api/v1/users/bulk', ['ids' => [$u1->id, $u2->id], 'action' => 'activate'])
            ->assertStatus(200)->assertJsonPath('success', true);
        $this->assertSame('active', $u2->fresh()->status);

        $this->postJson('/api/v1/users/bulk', ['ids' => [$u2->id], 'action' => 'deactivate'])
            ->assertStatus(200);
        $this->assertSame('inactive', $u2->fresh()->status);

        // Delete is deliberately NOT whitelisted for users.
        $this->postJson('/api/v1/users/bulk', ['ids' => [$u2->id], 'action' => 'delete'])
            ->assertStatus(422);
    }

    public function test_bulk_branches_delete_skips_with_users(): void
    {
        Sanctum::actingAs($this->admin());
        $this->setBusiness('retail');

        $branch = Branch::create(['name' => 'Main', 'code' => 'MAIN']);
        $this->user('cashier', $branch->id);

        $this->postJson('/api/v1/branches/bulk', ['ids' => [$branch->id], 'action' => 'delete'])
            ->assertStatus(200);

        // Branch with users is preserved, not silently deleted.
        $this->assertNotNull($branch->fresh());

        $empty = Branch::create(['name' => 'Empty', 'code' => 'EMPTY']);
        $this->postJson('/api/v1/branches/bulk', ['ids' => [$empty->id], 'action' => 'delete'])
            ->assertStatus(200);
        $this->assertNull($empty->fresh());
    }

    private function user(string $role, ?int $branchId = null): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@branch.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active', 'branch_id' => $branchId,
        ]);
    }
}
