<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Purchase invoices + partial receiving (POST /purchases, POST /purchases/{id}/receive).
 *
 * A purchase may be created as a PO (receive=false) and received later in one
 * or more batches. Stock is only incremented as goods actually arrive; the
 * received_quantity per line is never allowed to exceed the ordered quantity.
 */
class PurchaseReceivingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-pr@test.local', 'phone' => '+1000000001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier', 'email' => 'cashier-pr@test.local', 'phone' => '+1000000002',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function product(int $stock = 0): Product
    {
        return Product::create([
            'category_id' => Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'Item', 'sku' => 'ITM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 10, 'purchase_price' => 2, 'stock_quantity' => $stock,
            'low_stock_threshold' => 1, 'is_active' => true,
        ]);
    }

    private function supplier(): Supplier
    {
        return Supplier::create(['name' => 'Fresh Co.', 'phone' => '+1000111000']);
    }

    public function test_purchase_order_without_receive_does_not_touch_stock(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $supplier = $this->supplier();
        $product = $this->product(stock: 5);

        $r = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 2.00]],
            'paid_amount' => 0,
            'reference' => 'PO-1',
            'receive' => false,
        ]);

        $r->assertStatus(201)
            ->assertJsonPath('data.status', 'partial')
            ->assertJsonPath('data.items.0.received_quantity', 0);
        // Stock untouched; payable still recognized.
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 5]);
        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id, 'payable' => '20.00']);
    }

    public function test_partial_receive_increments_stock_and_received_quantity(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $supplier = $this->supplier();
        $product = $this->product(stock: 5);

        $purchase = Purchase::create([
            'supplier_id' => $supplier->id, 'user_id' => $admin->id, 'reference' => 'PO-2',
            'subtotal' => 20, 'tax' => 0, 'total' => 20, 'paid_amount' => 0,
            'credit_amount' => 20, 'status' => 'partial', 'purchase_date' => now()->toDateString(),
        ]);
        $item = PurchaseItem::create([
            'purchase_id' => $purchase->id, 'product_id' => $product->id, 'product_name' => 'Item',
            'quantity' => 10, 'received_quantity' => 0, 'unit_cost' => 2.00, 'line_total' => 20.00,
        ]);

        $this->postJson("/api/v1/purchases/{$purchase->id}/receive", [
            'items' => [['id' => $item->id, 'quantity' => 4]],
        ])->assertStatus(200)->assertJsonPath('data.status', 'partial');

        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 9]);
        $this->assertSame(4, $item->fresh()->received_quantity);
    }

    public function test_full_receive_sets_status_received(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $supplier = $this->supplier();
        $product = $this->product(stock: 0);

        $purchase = Purchase::create([
            'supplier_id' => $supplier->id, 'user_id' => $admin->id, 'reference' => 'PO-3',
            'subtotal' => 20, 'tax' => 0, 'total' => 20, 'paid_amount' => 20,
            'credit_amount' => 0, 'status' => 'partial', 'purchase_date' => now()->toDateString(),
        ]);
        $item = PurchaseItem::create([
            'purchase_id' => $purchase->id, 'product_id' => $product->id, 'product_name' => 'Item',
            'quantity' => 10, 'received_quantity' => 0, 'unit_cost' => 2.00, 'line_total' => 20.00,
        ]);

        $this->postJson("/api/v1/purchases/{$purchase->id}/receive", [
            'items' => [['id' => $item->id, 'quantity' => 10]],
        ])->assertStatus(200)->assertJsonPath('data.status', 'received');

        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 10]);
    }

    public function test_over_receive_is_rejected(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $supplier = $this->supplier();
        $product = $this->product(stock: 0);

        $purchase = Purchase::create([
            'supplier_id' => $supplier->id, 'user_id' => $admin->id, 'reference' => 'PO-4',
            'subtotal' => 20, 'tax' => 0, 'total' => 20, 'paid_amount' => 0,
            'credit_amount' => 20, 'status' => 'partial', 'purchase_date' => now()->toDateString(),
        ]);
        $item = PurchaseItem::create([
            'purchase_id' => $purchase->id, 'product_id' => $product->id, 'product_name' => 'Item',
            'quantity' => 10, 'received_quantity' => 0, 'unit_cost' => 2.00, 'line_total' => 20.00,
        ]);

        $this->postJson("/api/v1/purchases/{$purchase->id}/receive", [
            'items' => [['id' => $item->id, 'quantity' => 12]],
        ])->assertStatus(422);

        // Nothing was received.
        $this->assertSame(0, $item->fresh()->received_quantity);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 0]);
    }

    public function test_purchase_records_invoice_number_and_due_date(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $supplier = $this->supplier();
        $product = $this->product(stock: 5);

        $r = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 2.00]],
            'paid_amount' => 10,
            'reference' => 'PO-INV',
            'invoice_number' => 'INV-2026-001',
            'due_date' => now()->addDays(7)->toDateString(),
        ]);

        $r->assertStatus(201)
            ->assertJsonPath('data.invoice_number', 'INV-2026-001');
        $this->assertDatabaseHas('purchases', [
            'reference' => 'PO-INV', 'invoice_number' => 'INV-2026-001',
            'due_date' => now()->addDays(7)->toDateString(),
        ]);
    }

    public function test_receive_is_admin_only(): void
    {
        Sanctum::actingAs($this->cashier());
        $this->postJson('/api/v1/purchases')->assertStatus(403);
    }

    public function test_returning_a_partially_received_purchase_reverses_only_received_stock(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $supplier = $this->supplier();
        $product = $this->product(stock: 5);

        // PO created without receiving — stock stays 5.
        $id = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 2.00]],
            'paid_amount' => 0,
            'reference' => 'PO-RETURN',
            'receive' => false,
        ])->json('data.id');

        // Receive only 4 of 10: stock 5 → 9.
        $itemId = PurchaseItem::where('purchase_id', $id)->first()->id;
        $this->postJson("/api/v1/purchases/{$id}/receive", [
            'items' => [['id' => $itemId, 'quantity' => 4]],
        ])->assertStatus(200);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 9]);

        // Return reverses ONLY the 4 received units (value 8.00), never the full
        // ordered 10 — stock returns to the pre-receive level, not below zero.
        $this->postJson("/api/v1/purchases/{$id}/return")->assertStatus(200)
            ->assertJsonPath('data.status', 'returned');
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 5]);
        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id, 'payable' => '0.00']);

        // The inventory ledger is credited only for the value received (4 × 2).
        $inv = \App\Services\AccountService::account('INVENTORY');
        $this->assertDatabaseHas('account_transactions', [
            'account_id' => $inv->id,
            'type' => 'credit',
            'amount' => '8.00',
            'reference' => 'RET-PO-RETURN',
        ]);
    }

    public function test_cannot_receive_after_purchase_is_returned(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $supplier = $this->supplier();
        $product = $this->product(stock: 0);

        $id = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 2.00]],
            'paid_amount' => 0,
            'reference' => 'PO-RETURN-2',
            'receive' => false,
        ])->json('data.id');

        $this->postJson("/api/v1/purchases/{$id}/return")->assertStatus(200);
        $itemId = PurchaseItem::where('purchase_id', $id)->first()->id;
        $this->postJson("/api/v1/purchases/{$id}/receive", [
            'items' => [['id' => $itemId, 'quantity' => 1]],
        ])->assertStatus(422);
        // Stock untouched by the rejected receive.
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 0]);
    }
}
