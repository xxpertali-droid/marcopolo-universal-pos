<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PurchaseTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'@purchase.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function product(int $stock = 5): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat']);
        return Product::create([
            'category_id' => $cat->id, 'name' => 'Item', 'sku' => 'ITM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 10, 'purchase_price' => 2, 'stock_quantity' => $stock, 'low_stock_threshold' => 1, 'is_active' => true,
        ]);
    }

    public function test_admin_can_receive_stock_and_increases_supplier_payable(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $supplier = Supplier::create(['name' => 'Fresh Co.', 'phone' => '+1000111000']);
        $product = $this->product(stock: 5);

        $r = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 2.00]],
            'paid_amount' => 0,
            'reference' => 'PUR-TEST',
        ]);

        $r->assertStatus(201)->assertJsonPath('data.status', 'partial');
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 15]);
        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id, 'payable' => '20.00']);
        $this->assertDatabaseHas('stock_adjustments', ['product_id' => $product->id, 'type' => 'purchase', 'quantity_change' => 10]);
    }

    public function test_admin_can_return_purchase_and_reverse_stock(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $supplier = Supplier::create(['name' => 'Fresh Co.', 'phone' => '+1000111000']);
        $product = $this->product(stock: 5);

        $id = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 2.00]],
            'paid_amount' => 0,
        ])->json('data.id');

        $this->postJson("/api/v1/purchases/{$id}/return")->assertStatus(200)->assertJsonPath('data.status', 'returned');
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 5]);
        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id, 'payable' => '0.00']);
    }

    public function test_cashier_cannot_create_purchase(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $supplier = Supplier::create(['name' => 'Fresh Co.', 'phone' => '+1000111000']);
        $product = $this->product();
        $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 2.00]],
        ])->assertStatus(403);
    }

    public function test_admin_can_create_multi_item_purchase_with_totals_and_notes(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $supplier = Supplier::create(['name' => 'Fresh Co.', 'phone' => '+1000111000']);
        $p1 = $this->product(stock: 5);
        $p2 = Product::create([
            'category_id' => Category::create(['name' => 'Cat2', 'slug' => 'cat2'])->id,
            'name' => 'Item2', 'sku' => 'ITM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 9, 'purchase_price' => 3.50, 'stock_quantity' => 3, 'low_stock_threshold' => 1, 'is_active' => true,
        ]);

        $r = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [
                ['product_id' => $p1->id, 'quantity' => 10, 'unit_cost' => 2.00],
                ['product_id' => $p2->id, 'quantity' => 4, 'unit_cost' => 3.50],
            ],
            'paid_amount' => 10.00,
            'reference' => 'INV-1001',
            'notes' => 'Weekly restock',
            'purchase_date' => '2026-11-28',
        ]);

        $id = $r->json('data.id');
        $r->assertStatus(201)
            ->assertJsonPath('data.subtotal', '34.00')
            ->assertJsonPath('data.total', '34.00')
            ->assertJsonPath('data.credit_amount', '24.00')
            ->assertJsonPath('data.status', 'partial')
            ->assertJsonPath('data.notes', 'Weekly restock');

        // Purchase + items persisted inside a transaction
        $this->assertDatabaseHas('purchases', [
            'supplier_id' => $supplier->id, 'reference' => 'INV-1001',
            'subtotal' => '34.00', 'total' => '34.00', 'paid_amount' => '10.00',
            'credit_amount' => '24.00', 'notes' => 'Weekly restock', 'purchase_date' => '2026-11-28',
        ]);
        $this->assertDatabaseHas('purchase_items', ['purchase_id' => $id, 'product_id' => $p1->id, 'quantity' => 10, 'unit_cost' => '2.00', 'line_total' => '20.00']);
        $this->assertDatabaseHas('purchase_items', ['purchase_id' => $id, 'product_id' => $p2->id, 'quantity' => 4, 'unit_cost' => '3.50', 'line_total' => '14.00']);

        // Stock updated per line
        $this->assertDatabaseHas('products', ['id' => $p1->id, 'stock_quantity' => 15]);
        $this->assertDatabaseHas('products', ['id' => $p2->id, 'stock_quantity' => 7]);

        // Supplier payable = outstanding credit, with purchase + payment ledger entries
        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id, 'payable' => '24.00']);
        $this->assertDatabaseHas('supplier_ledger_entries', ['supplier_id' => $supplier->id, 'type' => 'purchase', 'amount' => '34.00', 'balance_after' => '34.00']);
        $this->assertDatabaseHas('supplier_ledger_entries', ['supplier_id' => $supplier->id, 'type' => 'payment', 'amount' => '10.00', 'balance_after' => '24.00']);
    }

    public function test_purchase_rejects_invalid_quantity(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $supplier = Supplier::create(['name' => 'Fresh Co.', 'phone' => '+1000111000']);
        $product = $this->product();
        $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 0, 'unit_cost' => 2.00]],
        ])->assertStatus(422);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 5]);
    }

    public function test_purchase_includes_tax_and_expenses_in_total_and_payable(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $supplier = Supplier::create(['name' => 'Fresh Co.', 'phone' => '+1000111000']);
        $product = $this->product(stock: 5);

        $r = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 2.00]],
            'tax' => 3.00,
            'expenses' => 5.00,
            'paid_amount' => 0,
            'reference' => 'PUR-EXP',
        ]);

        // total = subtotal(20) + tax(3) + expenses(5) = 28; unpaid ⇒ payable 28.
        $r->assertStatus(201)
            ->assertJsonPath('data.subtotal', '20.00')
            ->assertJsonPath('data.tax', '3.00')
            ->assertJsonPath('data.expenses', '5.00')
            ->assertJsonPath('data.total', '28.00')
            ->assertJsonPath('data.credit_amount', '28.00');
        $this->assertDatabaseHas('purchases', ['reference' => 'PUR-EXP', 'tax' => '3.00', 'expenses' => '5.00', 'total' => '28.00']);
        $this->assertDatabaseHas('suppliers', ['id' => $supplier->id, 'payable' => '28.00']);
        // Stock still received in full (10 units) regardless of extras.
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 15]);
    }

    public function test_purchase_rejects_negative_expenses(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $supplier = Supplier::create(['name' => 'Fresh Co.', 'phone' => '+1000111000']);
        $product = $this->product();
        $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 2.00]],
            'expenses' => -5,
        ])->assertStatus(422);
    }

    public function test_purchase_requires_supplier_and_line_items(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/purchases', ['supplier_id' => null, 'items' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['supplier_id', 'items']);
    }

    public function test_unauthenticated_cannot_create_purchase(): void
    {
        $supplier = Supplier::create(['name' => 'Fresh Co.', 'phone' => '+1000111000']);
        $product = $this->product();
        $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 2.00]],
        ])->assertStatus(401);
    }

    /**
     * Regression: a purchase whose line total exceeds Rs 99,999,999.99 must not
     * fail with SQLSTATE[22003] "Out of range value for column 'subtotal'".
     * decimal(10,2) capped money at ~100M; widened to decimal(12,2) so large
     * wholesale/catering purchases (unit_cost × quantity) persist.
     */
    public function test_purchase_accepts_line_total_beyond_100_million(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $supplier = Supplier::create(['name' => 'Bulk Co.', 'phone' => '+1000111000']);
        $product = $this->product(stock: 5);

        // 150,000 units × 1,000 = 150,000,000 — past the old decimal(10,2) cap.
        $r = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 150000, 'unit_cost' => 1000]],
            'paid_amount' => 0,
            'reference' => 'PUR-BULK',
        ]);

        $r->assertStatus(201)
            ->assertJsonPath('data.subtotal', '150000000.00')
            ->assertJsonPath('data.total', '150000000.00');
        $this->assertDatabaseHas('purchases', ['reference' => 'PUR-BULK', 'subtotal' => '150000000.00', 'total' => '150000000.00']);
        $this->assertDatabaseHas('purchase_items', ['purchase_id' => $r->json('data.id'), 'quantity' => 150000, 'unit_cost' => '1000.00', 'line_total' => '150000000.00']);
    }

    public function test_index_filters_purchases_by_supplier(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $s1 = Supplier::create(['name' => 'Fresh Co.', 'phone' => '+1000111000']);
        $s2 = Supplier::create(['name' => 'Other Co.', 'phone' => '+1000111001']);
        $product = $this->product();
        $this->postJson('/api/v1/purchases', ['supplier_id' => $s1->id, 'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 2.00]], 'paid_amount' => 0]);
        $this->postJson('/api/v1/purchases', ['supplier_id' => $s2->id, 'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 2.00]], 'paid_amount' => 0]);

        $r = $this->getJson('/api/v1/purchases?supplier_id='.$s1->id);
        $r->assertStatus(200)->assertJsonPath('data.meta.total', 1);
        $this->assertSame($s1->id, $r->json('data.items.0.supplier.id'));
    }

    /**
     * M2: the purchase list is business-scoped. A purchase whose items reference
     * another business's products must never surface in this business's list.
     */
    public function test_purchase_index_is_scoped_to_active_business(): void
    {
        \App\Models\Setting::set('business_type', 'restaurant');
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $supplier = Supplier::create(['name' => 'Fresh Co.', 'phone' => '+1000111000']);
        $product = $this->product();
        $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'unit_cost' => 2.00]],
            'paid_amount' => 0,
        ])->assertStatus(201);

        // A grocery purchase (leftover from another period) must not surface.
        $groCat = Category::create(['name' => 'Gro', 'slug' => 'gro']);
        $groProduct = Product::create([
            'category_id' => $groCat->id, 'name' => 'GroItem', 'sku' => 'GROP-'.substr(md5(uniqid('', true)), 0, 12),
            'selling_price' => 10, 'purchase_price' => 2, 'stock_quantity' => 5,
            'low_stock_threshold' => 1, 'is_active' => true, 'business_type' => 'grocery',
        ]);
        $groPurchase = \App\Models\Purchase::create([
            'supplier_id' => $supplier->id, 'user_id' => $admin->id,
            'reference' => 'GRO-PUR', 'subtotal' => 4, 'tax' => 0, 'expenses' => 0,
            'total' => 4, 'paid_amount' => 0, 'credit_amount' => 4,
            'status' => 'partial', 'purchase_date' => now()->toDateString(),
        ]);
        \App\Models\PurchaseItem::create([
            'purchase_id' => $groPurchase->id, 'product_id' => $groProduct->id,
            'product_name' => 'GroItem', 'quantity' => 2, 'received_quantity' => 0,
            'unit_cost' => 2, 'line_total' => 4,
        ]);

        $r = $this->getJson('/api/v1/purchases?per_page=100');
        $r->assertStatus(200);
        $refs = collect($r->json('data.items'))->pluck('reference')->all();
        $this->assertNotContains('GRO-PUR', $refs);
        $this->assertSame(1, $r->json('data.meta.total'));
    }
}
