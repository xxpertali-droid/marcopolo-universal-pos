<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BranchTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, ?int $branchId = null): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@branch.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active', 'branch_id' => $branchId,
        ]);
    }

    private function product(float $price = 10.00): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        return Product::create([
            'category_id' => $cat->id, 'name' => 'Item', 'sku' => 'ITM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => $price, 'purchase_price' => 3, 'stock_quantity' => 50, 'low_stock_threshold' => 1, 'is_active' => true,
        ]);
    }

    public function test_admin_can_create_and_list_branches(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->postJson('/api/v1/branches', ['name' => 'Gulshan', 'code' => 'GSH', 'address' => 'Block 4'])
            ->assertStatus(201)
            ->assertJsonPath('data.name', 'Gulshan');

        $r = $this->getJson('/api/v1/branches');
        $r->assertStatus(200)->assertJsonPath('data.0.name', 'Gulshan');
    }

    public function test_admin_can_update_branch(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $branch = Branch::create(['name' => 'Clifton', 'code' => 'CLF']);

        $this->putJson("/api/v1/branches/{$branch->id}", ['name' => 'Clifton Branch'])
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Clifton Branch');
    }

    public function test_branch_with_users_or_orders_cannot_be_deleted(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $branch = Branch::create(['name' => 'Saddar', 'code' => 'SDR']);
        $this->user('cashier', $branch->id);

        $this->deleteJson("/api/v1/branches/{$branch->id}")->assertStatus(422);
    }

    public function test_order_is_tagged_with_cashier_branch(): void
    {
        $branch = Branch::create(['name' => 'Gulshan', 'code' => 'GSH']);
        Sanctum::actingAs($this->user('cashier', $branch->id));
        $product = $this->product();

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $this->assertDatabaseHas('pos_orders', ['branch_id' => $branch->id]);
    }

    public function test_branch_report_aggregates_revenue(): void
    {
        $branch = Branch::create(['name' => 'Gulshan', 'code' => 'GSH']);
        Sanctum::actingAs($this->user('cashier', $branch->id));
        $product = $this->product(price: 10.00);
        $this->postJson('/api/v1/orders', ['items' => [['product_id' => $product->id, 'quantity' => 2]], 'payment_method' => 'cash']);

        Sanctum::actingAs($this->user('admin'));
        $r = $this->getJson('/api/v1/reports/branches');
        $r->assertStatus(200);
        $this->assertSame(1, $r->json('data.total_orders'));
        $this->assertEqualsWithDelta(21.75, (float) $r->json('data.branches.0.revenue'), 0.01);
    }

    public function test_cashier_cannot_manage_branches(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/branches', ['name' => 'Nope'])->assertStatus(403);
    }

    public function test_unauthenticated_cannot_access_branches(): void
    {
        $this->getJson('/api/v1/branches')->assertStatus(401);
    }

    public function test_sale_decrements_managed_branch_stock(): void
    {
        $branch = Branch::create(['name' => 'Gulshan', 'code' => 'GSH']);
        Sanctum::actingAs($this->user('cashier', $branch->id));
        $product = $this->product();
        \App\Models\BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 20]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $this->assertSame(17, (int) \App\Models\BranchStock::where('branch_id', $branch->id)->where('product_id', $product->id)->value('quantity'));
        $this->assertSame(47, (int) $product->fresh()->stock_quantity);
    }

    public function test_sale_rejects_insufficient_branch_stock(): void
    {
        $branch = Branch::create(['name' => 'Gulshan', 'code' => 'GSH']);
        Sanctum::actingAs($this->user('cashier', $branch->id));
        $product = $this->product();
        \App\Models\BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 4]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
            'payment_method' => 'cash',
        ])->assertStatus(422);

        $this->assertSame(4, (int) \App\Models\BranchStock::where('branch_id', $branch->id)->where('product_id', $product->id)->value('quantity'));
        $this->assertSame(50, (int) $product->fresh()->stock_quantity);
    }

    public function test_branch_stock_endpoint_lists_allocations(): void
    {
        $branch = Branch::create(['name' => 'Gulshan', 'code' => 'GSH']);
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product();
        \App\Models\BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => 12]);

        $r = $this->getJson("/api/v1/branches/{$branch->id}/stock");
        $r->assertStatus(200);
        $this->assertSame(12, $r->json('data.items.0.branch_stock'));
        $this->assertSame(38, $r->json('data.items.0.warehouse_stock'));
        $this->assertSame(50, $r->json('data.items.0.global_stock'));
    }

    public function test_register_open_is_tagged_with_cashier_branch(): void
    {
        $branch = Branch::create(['name' => 'Gulshan', 'code' => 'GSH']);
        Sanctum::actingAs($this->user('cashier', $branch->id));

        $this->postJson('/api/v1/cash-registers/open', ['opening_balance' => 500])
            ->assertStatus(201)
            ->assertJsonPath('data.branch_id', $branch->id);
    }
}
