<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * End-to-end verification of role-based access control, business isolation
 * and branch isolation. Exercises the real HTTP stack (middleware, route model
 * binding, global branch scope) with multiple branches and business types.
 */
class RbacBranchIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, ?int $branchId = null): User
    {
        return User::create([
            'name' => ucfirst($role),
            'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@rbac.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
            'branch_id' => $branchId,
        ]);
    }

    private function product(string $type = 'retail', int $stock = 50): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);

        return Product::create([
            'category_id' => $cat->id,
            'business_type' => $type,
            'name' => 'Item '.substr(md5(uniqid('', true)), 0, 6),
            'sku' => 'RBAC-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 100,
            'purchase_price' => 40,
            'stock_quantity' => $stock,
            'low_stock_threshold' => 1,
            'is_active' => true,
        ]);
    }

    private function branch(string $code): Branch
    {
        return Branch::create(['name' => 'Branch '.$code, 'code' => $code]);
    }

    private function sell(User $cashier, Product $product, int $qty = 1): int
    {
        Sanctum::actingAs($cashier);

        return $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => $qty]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data.id');
    }

    // ---- Role gate on the admin console API --------------------------------

    public function test_non_admin_roles_are_rejected_from_admin_routes(): void
    {
        foreach (['customer', 'rider', 'restaurant_owner', 'cashier', 'staff', 'manager'] as $role) {
            Sanctum::actingAs($this->user($role));

            foreach (['/api/v1/users', '/api/v1/audit-logs', '/api/v1/branches'] as $url) {
                $this->getJson($url)->assertStatus(403, "$role should be forbidden from $url");
            }
        }

        foreach (['admin', 'super_owner'] as $role) {
            Sanctum::actingAs($this->user($role));
            $this->getJson('/api/v1/users')->assertStatus(200);
            $this->getJson('/api/v1/branches')->assertStatus(200);
        }
    }

    public function test_guest_requests_are_unauthenticated(): void
    {
        $this->getJson('/api/v1/orders')->assertStatus(401);
        $this->getJson('/api/v1/users')->assertStatus(401);
        $this->getJson('/api/v1/inventory')->assertStatus(401);
    }

    public function test_business_admin_cannot_change_platform_settings(): void
    {
        Setting::set('business_type', 'retail');
        Sanctum::actingAs($this->user('admin'));

        $this->putJson('/api/v1/settings', ['business_type' => 'grocery'])->assertStatus(403);
        $this->assertSame('retail', Setting::value('business_type'));

        // A rejected business_type change must not persist module_overrides either.
        $this->putJson('/api/v1/settings', [
            'business_type' => 'grocery',
            'module_overrides' => ['grocery_store' => true],
        ])->assertStatus(403);
        $this->assertSame('{}', Setting::value('module_overrides', '{}'));

        $this->putJson('/api/v1/backups/settings', ['auto_backup' => true])->assertStatus(403);
        $this->postJson('/api/v1/settings/refresh-rates')->assertStatus(403);
        $this->postJson('/api/v1/demo/reset')->assertStatus(403);
    }

    // ---- Business isolation -------------------------------------------------

    public function test_orders_are_isolated_between_business_types(): void
    {
        Setting::set('business_type', 'retail');
        $cashier = $this->user('cashier');
        $orderId = $this->sell($cashier, $this->product('retail'));

        // Switch the active business to grocery.
        Setting::set('business_type', 'grocery');
        Sanctum::actingAs($this->user('admin'));

        $ids = collect($this->getJson('/api/v1/orders')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($orderId, $ids);

        $this->getJson("/api/v1/orders/{$orderId}")->assertStatus(403);
    }

    public function test_products_are_isolated_between_business_types(): void
    {
        Setting::set('business_type', 'retail');
        $retail = $this->product('retail');
        $grocery = $this->product('grocery');

        Sanctum::actingAs($this->user('admin'));
        $ids = collect($this->getJson('/api/v1/products')->assertOk()->json('data'))->pluck('id')->all();

        $this->assertContains($retail->id, $ids);
        $this->assertNotContains($grocery->id, $ids);
    }

    // ---- Branch isolation ---------------------------------------------------

    public function test_branch_cashier_sees_only_own_branch_orders(): void
    {
        Setting::set('business_type', 'retail');
        $a = $this->branch('A');
        $b = $this->branch('B');
        $product = $this->product();

        $orderA = $this->sell($this->user('cashier', $a->id), $product);
        $orderB = $this->sell($this->user('cashier', $b->id), $product);

        // Cashier A lists only branch A's orders and cannot open branch B's order.
        Sanctum::actingAs($this->user('cashier', $a->id));
        $ids = collect($this->getJson('/api/v1/orders')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$orderA], $ids);
        $this->getJson("/api/v1/orders/{$orderB}")->assertStatus(404);

        // An all-branches admin sees both.
        Sanctum::actingAs($this->user('admin'));
        $ids = collect($this->getJson('/api/v1/orders')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($orderA, $ids);
        $this->assertContains($orderB, $ids);
    }

    public function test_branch_cashier_cannot_widen_inventory_with_branch_param(): void
    {
        Setting::set('business_type', 'retail');
        $a = $this->branch('A');
        $b = $this->branch('B');
        $p1 = $this->product();
        $p2 = $this->product();
        Inventory::create(['branch_id' => $a->id, 'product_id' => $p1->id, 'quantity' => 10]);
        Inventory::create(['branch_id' => $b->id, 'product_id' => $p2->id, 'quantity' => 20]);

        Sanctum::actingAs($this->user('cashier', $a->id));

        $rows = collect($this->getJson('/api/v1/inventory')->assertOk()->json('data.items'));
        $this->assertCount(1, $rows);
        $this->assertSame($a->id, $rows->first()['branch_id']);

        // Asking for another branch returns nothing — never another branch's rows.
        $other = $this->getJson('/api/v1/inventory?branch_id='.$b->id)->assertOk()->json('data.items');
        $this->assertCount(0, $other);

        $valuation = $this->getJson('/api/v1/inventory/valuation?branch_id='.$b->id)->assertOk()->json('data');
        $this->assertCount(0, $valuation['rows'] ?? []);
    }

    public function test_branch_restricted_admin_is_limited_to_own_branch(): void
    {
        Setting::set('business_type', 'retail');
        $a = $this->branch('A');
        $b = $this->branch('B');
        $product = $this->product();
        $orderA = $this->sell($this->user('cashier', $a->id), $product);
        $orderB = $this->sell($this->user('cashier', $b->id), $product);
        $userB = $this->user('cashier', $b->id);
        $userA = $this->user('cashier', $a->id);

        Sanctum::actingAs($this->user('admin', $a->id));

        // Only their own branch is listed; branch management is read-own only.
        $branches = collect($this->getJson('/api/v1/branches')->assertOk()->json('data'));
        $this->assertSame([$a->id], $branches->pluck('id')->all());

        $this->postJson('/api/v1/branches', ['name' => 'New'])->assertStatus(403);
        $this->putJson("/api/v1/branches/{$b->id}", ['name' => 'Renamed'])->assertStatus(403);
        $this->putJson("/api/v1/branches/{$a->id}", ['name' => 'Renamed'])->assertOk();
        $this->deleteJson("/api/v1/branches/{$b->id}")->assertStatus(403);
        $this->getJson("/api/v1/branches/{$b->id}/stock")->assertStatus(403);
        $this->getJson("/api/v1/branches/{$a->id}/stock")->assertOk();

        // Branch report shows only their branch.
        $report = $this->getJson('/api/v1/reports/branches')->assertOk()->json('data');
        $this->assertSame([$a->id], collect($report['branches'])->pluck('id')->all());
        $this->assertSame(1, $report['total_orders']);

        // Orders are limited to the admin's branch.
        $ids = collect($this->getJson('/api/v1/orders')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$orderA], $ids);
        $this->assertNotContains($orderB, $ids);

        // User management is limited to their own branch.
        $userIds = collect($this->getJson('/api/v1/users')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($userA->id, $userIds);
        $this->assertNotContains($userB->id, $userIds);
        $this->putJson("/api/v1/users/{$userB->id}", ['name' => 'Hacked'])->assertStatus(403);
        $this->deleteJson("/api/v1/users/{$userB->id}")->assertStatus(403);

        // Creating a user always lands in the admin's own branch.
        $created = $this->postJson('/api/v1/users', [
            'name' => 'New Cashier',
            'email' => 'new-cashier-'.substr(md5(uniqid('', true)), 0, 8).'@rbac.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 14),
            'password' => 'Secret123',
            'password_confirmation' => 'Secret123',
            'role' => 'cashier',
            'branch_id' => $b->id,
        ])->assertStatus(201)->json('data');
        $this->assertSame($a->id, (int) $created['branch_id']);
    }

    public function test_branch_admin_cannot_operate_another_branch_register(): void
    {
        $a = $this->branch('A');
        $b = $this->branch('B');

        Sanctum::actingAs($this->user('cashier', $b->id));
        $registerB = $this->postJson('/api/v1/cash-registers/open', ['opening_balance' => 100])
            ->assertStatus(201)->json('data.id');

        Sanctum::actingAs($this->user('admin', $a->id));
        // Another branch's register is hidden by the branch scope (404, no existence leak).
        $this->getJson("/api/v1/cash-registers/{$registerB}")->assertStatus(404);

        Sanctum::actingAs($this->user('admin'));
        $this->getJson("/api/v1/cash-registers/{$registerB}")->assertOk();
    }

    public function test_branch_restricted_admin_cannot_count_or_transfer_from_another_branch(): void
    {
        Setting::set('business_type', 'retail');
        $a = $this->branch('A');
        $b = $this->branch('B');
        $product = $this->product();

        Sanctum::actingAs($this->user('admin', $a->id));

        $this->postJson('/api/v1/stock-counts', ['branch_id' => $b->id])->assertStatus(403);
        $count = $this->postJson('/api/v1/stock-counts', [])->assertStatus(201)->json('data');
        $this->assertSame($a->id, (int) $count['branch_id']);

        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id, 'from_branch_id' => $b->id, 'to_branch_id' => $a->id, 'quantity' => 1,
        ])->assertStatus(403);
    }

    public function test_super_owner_keeps_all_branches_access_even_when_assigned(): void
    {
        $a = $this->branch('A');
        $b = $this->branch('B');
        Setting::set('business_type', 'retail');
        $product = $this->product();
        $orderA = $this->sell($this->user('cashier', $a->id), $product);
        $orderB = $this->sell($this->user('cashier', $b->id), $product);

        Sanctum::actingAs($this->user('super_owner', $a->id));

        $branchIds = collect($this->getJson('/api/v1/branches')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($a->id, $branchIds);
        $this->assertContains($b->id, $branchIds);

        $orderIds = collect($this->getJson('/api/v1/orders')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($orderA, $orderIds);
        $this->assertContains($orderB, $orderIds);
    }

    public function test_users_are_isolated_between_business_types(): void
    {
        Setting::set('business_type', 'retail');
        $retailUser = $this->user('cashier');
        $retailUser->update(['business_type' => 'retail']);
        $groceryUser = $this->user('cashier');
        $groceryUser->update(['business_type' => 'grocery']);

        Sanctum::actingAs($this->user('admin'));

        $ids = collect($this->getJson('/api/v1/users')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($retailUser->id, $ids);
        $this->assertNotContains($groceryUser->id, $ids);

        // A foreign-business user cannot be edited (or re-tagged) or deleted.
        $this->putJson("/api/v1/users/{$groceryUser->id}", ['name' => 'Hacked'])->assertStatus(403);
        $this->deleteJson("/api/v1/users/{$groceryUser->id}")->assertStatus(403);
        $this->assertSame('grocery', $groceryUser->fresh()->business_type);
        $this->assertNotSame('Hacked', $groceryUser->fresh()->name);
    }
}
