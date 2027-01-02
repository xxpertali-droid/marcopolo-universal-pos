<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Regression tests for the account-security and branch-stock defects found in
 * the final audit:
 *  - an admin could reset a super owner's password / deactivate it without
 *    touching the `role` field (account takeover / lockout);
 *  - a deactivated account kept working with an already-issued token;
 *  - bulk deactivate could deactivate the acting admin or the super owner;
 *  - an unmanaged branch could sell stock allocated to another branch;
 *  - removing branch stock also removed reserved units;
 *  - fractional available stock was not rounded (false "insufficient stock").
 */
class SecurityAndStockFixTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, ?int $branchId = null, string $status = 'active'): User
    {
        return User::create([
            'name' => ucfirst(str_replace('_', ' ', $role)),
            'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@fix.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 10),
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => $status,
            'branch_id' => $branchId,
        ]);
    }

    private function product(float $stock = 10): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);

        return Product::create([
            'category_id' => $cat->id, 'name' => 'Item', 'sku' => 'FIX-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 10, 'purchase_price' => 3, 'stock_quantity' => $stock,
            'low_stock_threshold' => 1, 'is_active' => true, 'tracks_stock' => true,
        ]);
    }

    // ---- Account security ---------------------------------------------------

    public function test_admin_cannot_reset_a_super_owner_password_or_deactivate_it(): void
    {
        $admin = $this->user('admin');
        $owner = $this->user('super_owner');
        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/users/{$owner->id}", [
            'password' => 'Hijack#12345',
            'password_confirmation' => 'Hijack#12345',
        ])->assertStatus(403);

        $this->putJson("/api/v1/users/{$owner->id}", ['status' => 'inactive'])->assertStatus(403);

        $this->assertTrue(Hash::check('password123', $owner->fresh()->password));
        $this->assertSame('active', $owner->fresh()->status);
    }

    public function test_deactivated_user_token_is_rejected(): void
    {
        $cashier = $this->user('cashier');
        Sanctum::actingAs($cashier);
        $this->getJson('/api/v1/settings')->assertStatus(200);

        $cashier->update(['status' => 'inactive']);
        $this->getJson('/api/v1/settings')->assertStatus(403);
    }

    public function test_bulk_deactivate_skips_self_and_super_owner(): void
    {
        $admin = $this->user('admin');
        $owner = $this->user('super_owner');
        $cashier = $this->user('cashier');
        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/users/bulk', [
            'ids' => [$admin->id, $owner->id, $cashier->id],
            'action' => 'deactivate',
        ])->assertStatus(200);

        $this->assertSame('active', $admin->fresh()->status);
        $this->assertSame('active', $owner->fresh()->status);
        $this->assertSame('inactive', $cashier->fresh()->status);
    }

    // ---- Branch stock integrity --------------------------------------------

    public function test_unmanaged_branch_cannot_sell_stock_allocated_to_another_branch(): void
    {
        $a = Branch::create(['name' => 'A', 'code' => 'BRA']);
        $b = Branch::create(['name' => 'B', 'code' => 'BRB']);
        $product = $this->product(10);
        BranchStock::create(['branch_id' => $a->id, 'product_id' => $product->id, 'quantity' => 10]);

        Sanctum::actingAs($this->user('cashier', $b->id));
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 6]],
            'payment_method' => 'cash',
        ])->assertStatus(422);

        $this->assertEquals(10, (float) $product->fresh()->stock_quantity);
        $this->assertEquals(10, (float) BranchStock::where('branch_id', $a->id)->where('product_id', $product->id)->value('quantity'));
    }

    public function test_removing_branch_stock_preserves_reserved_quantity(): void
    {
        $branch = Branch::create(['name' => 'A', 'code' => 'BRA']);
        $product = $this->product(10);
        BranchStock::create([
            'branch_id' => $branch->id, 'product_id' => $product->id,
            'quantity' => 10, 'reserved_quantity' => 3,
        ]);

        $this->assertTrue($product->removeFromBranchStock($branch->id, 5));
        $row = BranchStock::where('branch_id', $branch->id)->where('product_id', $product->id)->first();
        $this->assertEquals(5, (float) $row->quantity);
        $this->assertEquals(3, (float) $row->reserved_quantity);

        // Only 2 units are free (5 on hand - 3 reserved): removing 3 must fail.
        $this->assertFalse($product->removeFromBranchStock($branch->id, 3));
        $this->assertEquals(5, (float) $row->fresh()->quantity);
    }

    public function test_available_stock_rounds_fractional_branch_quantities(): void
    {
        $branch = Branch::create(['name' => 'A', 'code' => 'BRA']);
        $product = $this->product(2.3);
        BranchStock::create([
            'branch_id' => $branch->id, 'product_id' => $product->id,
            'quantity' => 2.3, 'reserved_quantity' => 0.3,
        ]);

        $this->assertSame(2.0, $product->availableAt($branch->id));
    }

    public function test_adjust_branch_stock_ignores_a_branchless_user(): void
    {
        $product = $this->product(10);
        $product->adjustBranchStock(null, 5);

        $this->assertEquals(10, (float) $product->fresh()->stock_quantity);
        $this->assertSame(0, BranchStock::where('product_id', $product->id)->count());
    }
}
