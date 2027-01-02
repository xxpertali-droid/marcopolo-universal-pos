<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\PaymentMethod;
use App\Models\PosOrder;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PosOrderTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role = 'cashier'): User
    {
        return User::create([
            'name' => ucfirst($role).' User',
            'email' => $role.'@test.local',
            'phone' => '+10000000'.($role === 'admin' ? '1' : '2'),
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function makeProduct(int $price = 1000, int $stock = 10): Product
    {
        $cat = Category::create(['name' => 'Test Cat', 'slug' => 'test-cat']);
        return Product::create([
            'category_id' => $cat->id,
            'name' => 'Test Latte',
            'sku' => 'TST-001',
            'barcode' => '4000000000001',
            'selling_price' => $price,
            'purchase_price' => 500,
            'stock_quantity' => $stock,
            'low_stock_threshold' => 5,
            'is_active' => true,
        ]);
    }

    public function test_settings_return_default_tax_rate(): void
    {
        Setting::set('tax_rate', (string) Setting::DEFAULT_TAX_RATE);
        $user = $this->makeUser('admin');
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/settings')
            ->assertStatus(200)
            ->assertJsonPath('data.tax_rate', 0.0875)
            ->assertJsonPath('data.tax_rate_percent', 8.75);
    }

    public function test_cashier_can_create_discounted_order_and_decrements_stock(): void
    {
        Setting::set('tax_rate', (string) Setting::DEFAULT_TAX_RATE);
        $cashier = $this->makeUser('cashier');
        $product = $this->makeProduct(price: 10, stock: 10); // $10.00, 10 units
        Sanctum::actingAs($cashier);

        $response = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'card',
            'discount' => 2.00, // $2 off $20.00
        ]);

        $response->assertStatus(201);
        $order = PosOrder::find($response->json('data.id'));
        $this->assertEquals('20.00', $order->subtotal);
        $this->assertEquals('2.00', $order->discount_amount);
        $this->assertEquals('1.58', $order->tax);   // 18.00 * 0.0875 = 1.575 -> 1.58
        $this->assertEquals('19.58', $order->total); // 18.00 + 1.58
        $this->assertEquals('paid', $order->status);

        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 8]);
        $this->assertDatabaseHas('stock_adjustments', [
            'product_id' => $product->id,
            'type' => 'sale',
            'quantity_change' => -2,
        ]);
    }

    public function test_discount_cannot_exceed_subtotal(): void
    {
        Setting::set('tax_rate', (string) Setting::DEFAULT_TAX_RATE);
        $cashier = $this->makeUser('cashier');
        $product = $this->makeProduct(price: 10, stock: 10);
        Sanctum::actingAs($cashier);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
            'discount' => 99.00, // more than $10.00 subtotal
        ])->assertStatus(422);
    }

    public function test_product_lookup_by_barcode(): void
    {
        $cashier = $this->makeUser('cashier');
        $product = $this->makeProduct();
        Sanctum::actingAs($cashier);

        $this->getJson('/api/v1/products/lookup?code=4000000000001')
            ->assertStatus(200)
            ->assertJsonPath('data.id', $product->id);
    }

    public function test_product_lookup_unknown_returns_404(): void
    {
        $cashier = $this->makeUser('cashier');
        Sanctum::actingAs($cashier);

        $this->getJson('/api/v1/products/lookup?code=NOPE')
            ->assertStatus(404);
    }

    public function test_cashier_cannot_create_product(): void
    {
        $cashier = $this->makeUser('cashier');
        Sanctum::actingAs($cashier);

        $this->postJson('/api/v1/products', [
            'name' => 'Blocked',
            'category_id' => 1,
            'selling_price' => 5,
        ])->assertStatus(403);
    }

    public function test_unauthenticated_request_returns_401(): void
    {
        $this->getJson('/api/v1/settings')->assertStatus(401);
        $this->getJson('/api/v1/orders')->assertStatus(401);
    }

    public function test_admin_can_refund_order_and_restore_stock(): void
    {
        Setting::set('tax_rate', (string) Setting::DEFAULT_TAX_RATE);
        $admin = $this->makeUser('admin');
        $cashier = $this->makeUser('cashier');
        $product = $this->makeProduct(price: 10, stock: 10);
        Sanctum::actingAs($cashier);

        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
            'payment_method' => 'card',
        ])->json('data.id');

        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 7]);

        // Refund as admin.
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/orders/{$orderId}/refund")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'refunded');

        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 10]);
        $this->assertDatabaseHas('pos_orders', ['id' => $orderId, 'status' => 'refunded']);
        $this->assertDatabaseHas('stock_adjustments', [
            'product_id' => $product->id,
            'type' => 'refund',
            'quantity_change' => 3,
        ]);
    }

    public function test_cashier_cannot_refund_order(): void
    {
        Setting::set('tax_rate', (string) Setting::DEFAULT_TAX_RATE);
        $cashier = $this->makeUser('cashier');
        $admin = $this->makeUser('admin');
        $product = $this->makeProduct(price: 10, stock: 10);
        Sanctum::actingAs($cashier);
        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
        ])->json('data.id');

        $this->postJson("/api/v1/orders/{$orderId}/refund")->assertStatus(403);
    }

    public function test_refunding_a_split_tender_order_reverses_each_method_and_marks_payments_refunded(): void
    {
        Setting::set('tax_rate', '0');
        $admin = $this->makeUser('admin');
        $cashier = $this->makeUser('cashier');
        $product = $this->makeProduct(price: 100, stock: 10);
        PaymentMethod::create(['name' => 'Cash', 'code' => 'cash', 'is_cash' => true]);
        PaymentMethod::create(['name' => 'Card', 'code' => 'card', 'is_cash' => false]);
        Sanctum::actingAs($cashier);

        // Split tender: $60 cash + $40 card = $100 total (tax 0).
        $r = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [
                ['method_code' => 'cash', 'amount' => 60],
                ['method_code' => 'card', 'amount' => 40],
            ],
        ])->assertStatus(201);
        $orderId = $r->json('data.id');
        $orderNumber = $r->json('data.order_number');

        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseHas('payments', ['pos_order_id' => $orderId, 'status' => 'paid']);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/orders/{$orderId}/refund")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'refunded');

        // Each tender is reversed to ITS OWN account — CASH 60, BANK 40 — never
        // lumped onto the dominant method; SALES is debited for the total.
        $cash = \App\Services\AccountService::account('CASH');
        $bank = \App\Services\AccountService::account('BANK');
        $sales = \App\Services\AccountService::account('SALES');
        $ref = 'REV-'.$orderNumber;
        $this->assertDatabaseHas('account_transactions', ['account_id' => $cash->id, 'type' => 'credit', 'amount' => '60.00', 'reference' => $ref]);
        $this->assertDatabaseHas('account_transactions', ['account_id' => $bank->id, 'type' => 'credit', 'amount' => '40.00', 'reference' => $ref]);
        $this->assertDatabaseHas('account_transactions', ['account_id' => $sales->id, 'type' => 'debit', 'amount' => '100.00', 'reference' => $ref]);

        // Tender lines are marked refunded (no longer counted as settled).
        $this->assertDatabaseMissing('payments', ['pos_order_id' => $orderId, 'status' => 'paid']);
        $this->assertDatabaseHas('payments', ['pos_order_id' => $orderId, 'status' => 'refunded']);

        // Stock restored + order refunded.
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 10]);
        $this->assertDatabaseHas('pos_orders', ['id' => $orderId, 'status' => 'refunded']);
    }

    public function test_order_is_idempotent_by_client_ref(): void
    {
        Sanctum::actingAs($this->makeUser('cashier'));
        $product = $this->makeProduct(price: 1000, stock: 10);
        $ref = 'uuid-'.substr(md5(uniqid('', true)), 0, 16);

        $first = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
            'client_ref' => $ref,
        ])->assertStatus(201)->json('data');

        // Replaying the same ref (offline sync retry) must NOT create a duplicate.
        $second = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
            'client_ref' => $ref,
        ])->assertStatus(200)->json('data');

        $this->assertSame($first['id'], $second['id']);
        $this->assertSame(1, PosOrder::count());
        // Stock deducted exactly once (10 - 2 = 8).
        $this->assertSame(8, (int) $product->fresh()->stock_quantity);
        $this->assertDatabaseCount('pos_order_items', 1);
    }

    /**
     * M4/M6: a sale that fails validation (here: requesting more stock than the
     * product has) must leave BOTH inventory and the financial ledger untouched —
     * the whole unit of work rolls back. No order, no stock adjustment, no
     * account transaction, no variant decrement.
     */
    public function test_failed_sale_does_not_modify_inventory_or_financials(): void
    {
        Setting::set('tax_rate', (string) Setting::DEFAULT_TAX_RATE);
        $cashier = $this->makeUser('cashier');
        $product = $this->makeProduct(price: 10, stock: 3); // only 3 in stock
        Sanctum::actingAs($cashier);

        $before = \App\Models\StockAdjustment::count();
        $beforeTx = \App\Models\AccountTransaction::count();

        // Request 5 units when only 3 exist -> 422.
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
            'payment_method' => 'card',
        ])->assertStatus(422);

        // Stock unchanged, no order, no stock-adjustment, no ledger entry.
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 3]);
        $this->assertSame(0, PosOrder::count());
        $this->assertSame($before, \App\Models\StockAdjustment::count());
        $this->assertSame($beforeTx, \App\Models\AccountTransaction::count());
    }

    /**
     * M6: quantity/weight caps are enforced at the request boundary, so a
     * malformed client cannot post an absurd total (which would inflate loyalty,
     * AR and stock deductions). Over-cap is refused before any write.
     */
    public function test_order_rejects_quantity_over_cap(): void
    {
        $cashier = $this->makeUser('cashier');
        $product = $this->makeProduct(price: 10, stock: 9999999);
        Sanctum::actingAs($cashier);

        // 1,000,001 > the 1,000,000 cap in StoreOrderRequest.
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1000001]],
            'payment_method' => 'card',
        ])->assertStatus(422);

        $this->assertSame(0, PosOrder::count());
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 9999999]);
    }

    public function test_order_rejects_weight_over_cap(): void
    {
        $cashier = $this->makeUser('cashier');
        $product = $this->makeProduct(price: 10, stock: 9999999);
        Sanctum::actingAs($cashier);

        // 1,000,001 kg > the 1,000,000 cap on weight.
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'weight' => 1000001]],
            'payment_method' => 'card',
        ])->assertStatus(422);

        $this->assertSame(0, PosOrder::count());
    }
}
