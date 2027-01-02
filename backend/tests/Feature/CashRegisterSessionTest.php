<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\CashRegister;
use App\Models\CashRegisterSession;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Register;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CashRegisterSessionTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@crs.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function branch(): Branch
    {
        return Branch::create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true]);
    }

    private function register(): Register
    {
        return Register::create(['name' => 'Counter 1', 'code' => 'C1', 'is_active' => true]);
    }

    private function product(float $price = 10.00, int $stock = 50): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        return Product::create([
            'category_id' => $cat->id, 'name' => 'Item', 'sku' => 'ITM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => $price, 'purchase_price' => 3, 'stock_quantity' => $stock,
            'low_stock_threshold' => 1, 'is_active' => true,
        ]);
    }

    public function test_cashier_can_open_shift_on_physical_register(): void
    {
        $register = $this->register();
        Sanctum::actingAs($this->user('cashier'));
        $r = $this->postJson('/api/v1/cash-registers/open', ['opening_balance' => 100, 'register_id' => $register->id]);
        $r->assertStatus(201)
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.register_id', $register->id);
    }

    public function test_cash_register_session_alias_creates_row(): void
    {
        $register = $this->register();
        $cashier = $this->user('cashier');

        $session = CashRegisterSession::create([
            'user_id' => $cashier->id, 'register_id' => $register->id, 'branch_id' => $this->branch()->id,
            'opening_balance' => 100, 'status' => 'open', 'opened_at' => now(),
        ]);

        $this->assertDatabaseHas('cash_registers', ['id' => $session->id, 'register_id' => $register->id]);
        $this->assertTrue($session->isOpen());
    }

    public function test_bank_transfer_appears_in_reconciliation(): void
    {
        $cashier = $this->user('cashier');
        $register = $this->register();
        Sanctum::actingAs($cashier);
        $rid = $this->postJson('/api/v1/cash-registers/open', ['opening_balance' => 100, 'register_id' => $register->id])->json('data.id');

        $product = $this->product(price: 10.00);
        // Cash sale of 20.
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        // Record a bank-transfer tender against a second order (settled in full).
        $second = \App\Models\PosOrder::create([
            'order_number' => 'POS-'.substr(md5(uniqid('', true)), 0, 16), 'user_id' => $cashier->id, 'branch_id' => $this->branch()->id,
            'cash_register_id' => $rid, 'subtotal' => 10, 'tax' => 0, 'total' => 10, 'paid_amount' => 10,
            'payment_method' => 'bank_transfer', 'status' => 'paid',
        ]);
        \App\Models\PosOrderItem::create([
            'pos_order_id' => $second->id, 'product_id' => $product->id, 'product_name' => $product->name,
            'unit_price' => 10, 'quantity' => 1, 'line_total' => 10,
        ]);
        $bank = PaymentMethod::create(['name' => 'Bank Transfer', 'code' => 'bank_transfer', 'is_cash' => false]);
        \App\Models\Payment::create([
            'pos_order_id' => $second->id, 'payment_method_id' => $bank->id, 'cash_register_id' => $rid,
            'amount' => 10, 'change_amount' => 0, 'status' => 'paid', 'paid_at' => now(),
        ]);

        // Cash sale: 2 × 10 = 20 + 8.75% tax = 21.75. expected = 100 + 21.75 = 121.75.
        $r = $this->postJson("/api/v1/cash-registers/{$rid}/close", ['actual_balance' => 121.75]);
        $r->assertStatus(200)
            ->assertJsonPath('data.cash_sales', '21.75')
            ->assertJsonPath('data.expected_balance', '121.75')
            ->assertJsonPath('data.bank_transfer_sales', '10.00');
    }
}
