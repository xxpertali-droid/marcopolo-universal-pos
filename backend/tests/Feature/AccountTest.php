<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use App\Services\AccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@acct.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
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

    public function test_chart_of_accounts_seeds_system_accounts(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $r = $this->getJson('/api/v1/accounts');
        $r->assertStatus(200);
        $codes = collect($r->json('data'))->pluck('code');
        $this->assertTrue($codes->contains('CASH'));
        $this->assertTrue($codes->contains('SALES'));
        $this->assertTrue($codes->contains('EXPENSE'));
    }

    public function test_admin_can_create_custom_account(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->postJson('/api/v1/accounts', ['code' => 'CASH2', 'name' => 'Petty Cash', 'type' => 'asset', 'opening_balance' => 500])
            ->assertStatus(201)
            ->assertJsonPath('data.balance', '500.00');
    }

    public function test_transfer_between_accounts_is_balanced(): void
    {
        Sanctum::actingAs($this->user('admin'));
        AccountService::ensureSystemAccounts();
        $cash = Account::where('code', 'CASH')->firstOrFail();
        $bank = Account::where('code', 'BANK')->firstOrFail();

        $this->postJson('/api/v1/accounts/transfer', [
            'from_account_id' => $cash->id, 'to_account_id' => $bank->id, 'amount' => 100, 'description' => 'Float',
        ])->assertStatus(201);

        $this->assertDatabaseHas('account_transactions', ['account_id' => $cash->id, 'type' => 'credit', 'amount' => '100.00']);
        $this->assertDatabaseHas('account_transactions', ['account_id' => $bank->id, 'type' => 'debit', 'amount' => '100.00']);
    }

    public function test_expense_posts_to_ledger(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->postJson('/api/v1/expenses', ['category' => 'utilities', 'description' => 'Electricity', 'amount' => 50, 'expense_date' => '2026-11-30'])
            ->assertStatus(201);

        $this->assertDatabaseHas('account_transactions', ['type' => 'debit', 'amount' => '50.00', 'description' => 'Electricity']);
        $this->assertDatabaseHas('account_transactions', ['type' => 'credit', 'amount' => '50.00', 'description' => 'Electricity']);
        $this->assertSame('50.00', (string) Account::where('code', 'EXPENSE')->firstOrFail()->balance());
    }

    public function test_cash_sale_posts_cash_and_income(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product(price: 10.00);
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $this->assertDatabaseHas('account_transactions', ['type' => 'debit', 'amount' => '21.75', 'description' => 'Sale POS-1001']);
        $this->assertDatabaseHas('account_transactions', ['type' => 'credit', 'amount' => '21.75', 'description' => 'Sale POS-1001']);
    }

    public function test_customer_payment_posts_cash_and_receivable(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $customer = Customer::create(['name' => 'Ali', 'phone' => '+1000111000']);
        $customer->charge(100, 'T-1', 'Credit', null);

        $this->postJson("/api/v1/customers/{$customer->id}/payments", ['amount' => 40])->assertStatus(201);

        $this->assertDatabaseHas('account_transactions', ['type' => 'debit', 'amount' => '40.00']);
        $this->assertDatabaseHas('account_transactions', ['type' => 'credit', 'amount' => '40.00']);
    }

    public function test_customer_payment_debits_the_route_bound_customer_not_the_first_row(): void
    {
        // Regression: lockForUpdate() on a model INSTANCE drops the where-clause
        // (SQL becomes `select * from customers for update`), so recording a
        // payment on a non-first customer used to deduct from the FIRST row.
        Sanctum::actingAs($this->user('cashier'));
        $first = Customer::create(['name' => 'First', 'phone' => '+1000111001']);
        $target = Customer::create(['name' => 'Target', 'phone' => '+1000111002']);

        $first->charge(500, 'T-1', 'Credit', null);
        $target->charge(500, 'T-2', 'Credit', null);

        $this->postJson("/api/v1/customers/{$target->id}/payments", ['amount' => 200])->assertStatus(201);

        $this->assertSame('500.00', (string) $first->fresh()->balance, 'First customer must be untouched');
        $this->assertSame('300.00', (string) $target->fresh()->balance, 'Route-bound customer must be debited');
    }

    public function test_trial_balance_nets_to_zero_after_activity(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product(price: 10.00);
        $this->postJson('/api/v1/orders', ['items' => [['product_id' => $product->id, 'quantity' => 1]], 'payment_method' => 'cash']);
        $this->postJson('/api/v1/expenses', ['category' => 'rent', 'amount' => 20, 'expense_date' => '2026-11-30']);

        $r = $this->getJson('/api/v1/accounts/trial-balance');
        $r->assertStatus(200);
        $this->assertEqualsWithDelta($r->json('data.total_debits'), $r->json('data.total_credits'), 0.01);
    }

    public function test_income_statement_reflects_sales_minus_expenses(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product(price: 10.00);
        $this->postJson('/api/v1/orders', ['items' => [['product_id' => $product->id, 'quantity' => 2]], 'payment_method' => 'cash']);
        $this->postJson('/api/v1/expenses', ['category' => 'rent', 'amount' => 10, 'expense_date' => '2026-11-30']);

        $r = $this->getJson('/api/v1/accounts/income-statement');
        $r->assertStatus(200);
        $this->assertEquals(21.75, (float) $r->json('data.income'));
        $this->assertEquals(10.00, (float) $r->json('data.expenses'));
        $this->assertEquals(11.75, (float) $r->json('data.net_profit'));
    }

    public function test_unauthenticated_cannot_access_accounts(): void
    {
        $this->getJson('/api/v1/accounts')->assertStatus(401);
    }
}
