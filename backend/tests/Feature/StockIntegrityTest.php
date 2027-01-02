<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Guards the branch-aware stock invariants that caused the
 * "Insufficient stock for X (only 1 left)" bug: the POS must validate and
 * report the *branch allocation* a sale may draw on, not the global quantity,
 * and every sale/refund/quotation-conversion must move branch stock in step
 * with the global pool.
 */
class StockIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, ?int $branchId = null): User
    {
        return User::create([
            'name' => ucfirst($role),
            'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@integrity.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
            'branch_id' => $branchId,
        ]);
    }

    private function product(float $price = 10.00, int $stock = 50): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        return Product::create([
            'category_id' => $cat->id,
            'name' => 'Bagel & Cream Cheese',
            'sku' => 'BRK-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => $price,
            'purchase_price' => 3,
            'stock_quantity' => $stock,
            'low_stock_threshold' => 1,
            'is_active' => true,
        ]);
    }

    private function allocate(Branch $branch, Product $product, int $qty): void
    {
        BranchStock::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'quantity' => $qty]);
    }

    private function branchStock(Branch $branch, Product $product): int
    {
        return (int) BranchStock::where('branch_id', $branch->id)->where('product_id', $product->id)->value('quantity');
    }

    /**
     * The exact reported scenario: a product shows plenty of global stock but
     * only a tiny branch allocation. A sale at that branch must be validated
     * against the branch allocation and rejected when it exceeds it — even
     * though the global quantity looks large.
     */
    public function test_sale_is_validated_against_branch_allocation_not_global(): void
    {
        $branch = Branch::create(['name' => 'Main', 'code' => 'MAIN']);
        Sanctum::actingAs($this->user('cashier', $branch->id));
        $product = $this->product(stock: 15201); // global looks plentiful
        $this->allocate($branch, $product, 1);    // but the branch only holds 1

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Insufficient stock for "Bagel & Cream Cheese" (only 1 left).');

        // No stock moved.
        $this->assertSame(15201, (int) $product->fresh()->stock_quantity);
        $this->assertSame(1, $this->branchStock($branch, $product));
    }

    /**
     * A sale within the branch allocation succeeds and decrements both the
     * branch allocation and the global pool by the same amount.
     */
    public function test_sale_within_branch_allocation_decrements_both(): void
    {
        $branch = Branch::create(['name' => 'Main', 'code' => 'MAIN']);
        Sanctum::actingAs($this->user('cashier', $branch->id));
        $product = $this->product(stock: 50);
        $this->allocate($branch, $product, 10);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 4]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $this->assertSame(46, (int) $product->fresh()->stock_quantity);
        $this->assertSame(6, $this->branchStock($branch, $product));
    }

    /**
     * GET /products must return the branch-aware `available_stock` so the POS
     * grid and the backend validation agree (frontend bug root cause).
     */
    public function test_products_payload_reports_branch_available_stock(): void
    {
        $branch = Branch::create(['name' => 'Main', 'code' => 'MAIN']);
        Sanctum::actingAs($this->user('cashier', $branch->id));
        $product = $this->product(stock: 15201);
        $this->allocate($branch, $product, 1);

        $r = $this->getJson('/api/v1/products');
        $r->assertStatus(200);
        $item = collect($r->json('data'))->firstWhere('id', $product->id);
        $this->assertSame(1, (int) $item['available_stock']);
    }

    /**
     * A refund restores both the global pool and the branch allocation.
     */
    public function test_refund_restores_branch_stock(): void
    {
        $branch = Branch::create(['name' => 'Main', 'code' => 'MAIN']);
        $cashier = $this->user('cashier', $branch->id);
        Sanctum::actingAs($cashier);
        $product = $this->product(stock: 50);
        $this->allocate($branch, $product, 10);

        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 4]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data.id');

        $this->assertSame(46, (int) $product->fresh()->stock_quantity);
        $this->assertSame(6, $this->branchStock($branch, $product));

        // Refunds are admin-only.
        Sanctum::actingAs($this->user('admin'));
        $this->postJson("/api/v1/orders/{$orderId}/refund", ['reason' => 'Test refund'])
            ->assertStatus(200);

        $this->assertSame(50, (int) $product->fresh()->stock_quantity);
        $this->assertSame(10, $this->branchStock($branch, $product));
    }

    /**
     * Quotation conversion must be branch-aware: validate against the branch
     * allocation, decrement branch stock, tag the order with the branch and
     * post to the ledger (all were previously missing).
     */
    public function test_quotation_conversion_is_branch_aware(): void
    {
        $branch = Branch::create(['name' => 'Main', 'code' => 'MAIN']);
        $cashier = $this->user('cashier', $branch->id);
        Sanctum::actingAs($cashier);
        $product = $this->product(price: 10.00, stock: 50);
        $this->allocate($branch, $product, 10);

        $quotationId = $this->postJson('/api/v1/quotations', [
            'items' => [['product_id' => $product->id, 'quantity' => 3, 'unit_price' => 10.00]],
            'discount' => 0,
            'valid_until' => '2026-12-31',
        ])->assertStatus(201)->json('data.id');

        $orderId = $this->postJson("/api/v1/quotations/{$quotationId}/convert", ['payment_method' => 'cash'])
            ->assertStatus(201)->json('data.id');

        $this->assertSame(47, (int) $product->fresh()->stock_quantity);
        $this->assertSame(7, $this->branchStock($branch, $product));

        $order = \App\Models\PosOrder::find($orderId);
        $this->assertNotNull($order);
        $this->assertSame($branch->id, (int) $order->branch_id);

        // Ledger posted (balanced sale): a CASH debit + SALES credit exist.
        $this->assertDatabaseHas('account_transactions', ['type' => 'debit', 'description' => 'Sale '.$order->order_number]);
        $this->assertDatabaseHas('account_transactions', ['type' => 'credit', 'description' => 'Sale '.$order->order_number]);
    }

    /**
     * A quotation cannot be converted when the branch allocation is too small,
     * even if the global pool is large (the Bagel & Cream Cheese shape).
     */
    public function test_quotation_conversion_rejects_insufficient_branch_stock(): void
    {
        $branch = Branch::create(['name' => 'Main', 'code' => 'MAIN']);
        Sanctum::actingAs($this->user('cashier', $branch->id));
        $product = $this->product(price: 10.00, stock: 15201);
        $this->allocate($branch, $product, 1);

        $quotationId = $this->postJson('/api/v1/quotations', [
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_price' => 10.00]],
            'discount' => 0,
            'valid_until' => '2026-12-31',
        ])->assertStatus(201)->json('data.id');

        $this->postJson("/api/v1/quotations/{$quotationId}/convert", ['payment_method' => 'cash'])
            ->assertStatus(422);

        $this->assertSame(15201, (int) $product->fresh()->stock_quantity);
        $this->assertSame(1, $this->branchStock($branch, $product));
    }
}
