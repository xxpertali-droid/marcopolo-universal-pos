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

class StockTransferTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-'.substr(md5(uniqid('', true)), 0, 16).'@t.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function product(int $stock = 100): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        return Product::create([
            'category_id' => $cat->id, 'name' => 'Item', 'sku' => 'ITM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 10, 'purchase_price' => 3, 'stock_quantity' => $stock, 'low_stock_threshold' => 1, 'is_active' => true,
        ]);
    }

    private function branch(string $name = 'Gulshan'): Branch
    {
        return Branch::create(['name' => $name, 'code' => strtoupper(substr($name, 0, 3)).substr(md5(uniqid()), 0, 16)]);
    }

    public function test_admin_can_transfer_from_warehouse_to_branch(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product(50);
        $to = $this->branch();

        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id, 'to_branch_id' => $to->id, 'quantity' => 20,
        ])->assertStatus(201)->assertJsonPath('data.quantity', 20);

        // A warehouse→branch transfer only REALLOCATES units that already exist:
        // the global total (stock_quantity) is conserved, the branch allocation
        // grows by the transferred qty, and the derived warehouse pool shrinks by
        // exactly the same qty. (Calling adjustStock(-qty) here as well would
        // destroy qty units — the global total would drop to 30 instead of 50.)
        $this->assertSame(50, (int) $product->fresh()->stock_quantity);
        $this->assertSame(30, (int) $product->fresh()->warehouseAt());
        $this->assertDatabaseHas('branch_stock', ['branch_id' => $to->id, 'product_id' => $product->id, 'quantity' => 20]);
        $this->assertDatabaseHas('stock_transfers', ['product_id' => $product->id, 'to_branch_id' => $to->id, 'from_branch_id' => null, 'quantity' => 20]);
    }

    public function test_admin_can_transfer_between_branches_conserving_total(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product(100);
        $a = $this->branch('Clifton');
        $b = $this->branch('Saddar');

        BranchStock::create(['branch_id' => $a->id, 'product_id' => $product->id, 'quantity' => 30]);
        BranchStock::create(['branch_id' => $b->id, 'product_id' => $product->id, 'quantity' => 10]);

        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id, 'from_branch_id' => $a->id, 'to_branch_id' => $b->id, 'quantity' => 5,
        ])->assertStatus(201);

        // Total on hand is conserved; allocations move.
        $this->assertSame(100, (int) $product->fresh()->stock_quantity);
        $this->assertSame(25, (int) BranchStock::where('branch_id', $a->id)->where('product_id', $product->id)->value('quantity'));
        $this->assertSame(15, (int) BranchStock::where('branch_id', $b->id)->where('product_id', $product->id)->value('quantity'));
    }

    public function test_transfer_rejects_insufficient_source(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product(100);
        $a = $this->branch('Clifton');
        $b = $this->branch('Saddar');

        BranchStock::create(['branch_id' => $a->id, 'product_id' => $product->id, 'quantity' => 5]);

        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id, 'from_branch_id' => $a->id, 'to_branch_id' => $b->id, 'quantity' => 10,
        ])->assertStatus(422);

        // Nothing moved.
        $this->assertSame(5, (int) BranchStock::where('branch_id', $a->id)->where('product_id', $product->id)->value('quantity'));
        $this->assertDatabaseCount('stock_transfers', 0);
    }

    public function test_transfer_rejects_insufficient_warehouse(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product(3);
        $b = $this->branch();

        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id, 'to_branch_id' => $b->id, 'quantity' => 10,
        ])->assertStatus(422);
    }

    public function test_warehouse_transfer_rejected_when_stock_already_distributed(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product(50);
        $a = $this->branch('Clifton');
        $b = $this->branch('Saddar');

        // All 50 units are already allocated to branch A → warehouse is empty.
        BranchStock::create(['branch_id' => $a->id, 'product_id' => $product->id, 'quantity' => 50]);

        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id, 'to_branch_id' => $b->id, 'quantity' => 1,
        ])->assertStatus(422);
    }

    public function test_transfer_rejects_same_branch(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product(10);
        $a = $this->branch();

        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id, 'from_branch_id' => $a->id, 'to_branch_id' => $a->id, 'quantity' => 1,
        ])->assertStatus(422);
    }

    public function test_cashier_cannot_create_transfer(): void
    {
        $cashier = User::create([
            'name' => 'Cashier', 'email' => 'cashier-'.substr(md5(uniqid('', true)), 0, 16).'@t.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
        Sanctum::actingAs($cashier);
        $product = $this->product(10);
        $b = $this->branch();

        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id, 'to_branch_id' => $b->id, 'quantity' => 1,
        ])->assertStatus(403);
    }

    public function test_unauthenticated_cannot_list_transfers(): void
    {
        $this->getJson('/api/v1/stock-transfers')->assertStatus(401);
    }

    public function test_index_lists_transfer_history(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product(50);
        $b = $this->branch();

        $this->postJson('/api/v1/stock-transfers', ['product_id' => $product->id, 'to_branch_id' => $b->id, 'quantity' => 7]);

        $this->getJson('/api/v1/stock-transfers')
            ->assertStatus(200)
            ->assertJsonPath('data.meta.total', 1)
            ->assertJsonPath('data.items.0.quantity', 7);
    }

    /**
     * M2: transfer history is business-scoped. A transfer of another business's
     * product must never surface in this business's transfer list.
     */
    public function test_index_is_scoped_to_active_business(): void
    {
        \App\Models\Setting::set('business_type', 'restaurant');
        Sanctum::actingAs($this->admin());
        $product = $this->product(50);
        $b = $this->branch();
        $this->postJson('/api/v1/stock-transfers', ['product_id' => $product->id, 'to_branch_id' => $b->id, 'quantity' => 7]);

        // A grocery transfer (leftover from another period).
        $groCat = Category::create(['name' => 'Gro', 'slug' => 'gro']);
        $groProduct = Product::create([
            'category_id' => $groCat->id, 'name' => 'GroItem', 'sku' => 'GROT-'.substr(md5(uniqid('', true)), 0, 12),
            'selling_price' => 10, 'purchase_price' => 3, 'stock_quantity' => 50,
            'low_stock_threshold' => 1, 'is_active' => true, 'business_type' => 'grocery',
        ]);
        \App\Models\StockTransfer::create([
            'product_id' => $groProduct->id, 'from_branch_id' => null, 'to_branch_id' => $b->id,
            'quantity' => 3, 'user_id' => $this->admin()->id,
        ]);

        $r = $this->getJson('/api/v1/stock-transfers');
        $r->assertStatus(200);
        $this->assertSame(1, $r->json('data.meta.total'));
        $this->assertSame((int) $product->id, (int) $r->json('data.items.0.product.id'));
    }
}
