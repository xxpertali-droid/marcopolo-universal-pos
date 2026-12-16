<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\FiscalPeriod;
use App\Models\User;
use App\Services\AccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountingTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@acct.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function accounts(): array
    {
        AccountService::ensureSystemAccounts();
        return [
            'cash' => Account::where('code', 'CASH')->first()->id,
            'equity' => Account::where('code', 'EQUITY')->first()->id,
            'sales' => Account::where('code', 'SALES')->first()->id,
        ];
    }

    public function test_admin_can_post_balanced_journal_entry(): void
    {
        $a = $this->accounts();
        Sanctum::actingAs($this->user('admin'));

        $r = $this->postJson('/api/v1/journal-entries', [
            'date' => now()->toDateString(),
            'reference' => 'JE-TEST-1',
            'description' => 'Owner investment',
            'lines' => [
                ['account_id' => $a['cash'], 'debit' => 1000, 'credit' => 0],
                ['account_id' => $a['equity'], 'debit' => 0, 'credit' => 1000],
            ],
        ]);

        $r->assertStatus(201)
            ->assertJsonCount(2, 'data.lines')
            ->assertJsonPath('data.reference', 'JE-TEST-1');

        $this->assertDatabaseCount('journal_entries', 1);
        $this->assertDatabaseCount('journal_entry_lines', 2);
        $this->assertDatabaseCount('account_transactions', 2);
    }

    public function test_unbalanced_journal_is_rejected(): void
    {
        $a = $this->accounts();
        Sanctum::actingAs($this->user('admin'));

        $this->postJson('/api/v1/journal-entries', [
            'date' => now()->toDateString(),
            'lines' => [
                ['account_id' => $a['cash'], 'debit' => 100, 'credit' => 0],
                ['account_id' => $a['equity'], 'debit' => 0, 'credit' => 50],
            ],
        ])->assertStatus(422);

        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_balance_sheet_balances(): void
    {
        $a = $this->accounts();
        Sanctum::actingAs($this->user('admin'));

        // Owner invests 1000 cash → assets = equity = 1000.
        $this->postJson('/api/v1/journal-entries', [
            'date' => now()->toDateString(),
            'lines' => [
                ['account_id' => $a['cash'], 'debit' => 1000],
                ['account_id' => $a['equity'], 'credit' => 1000],
            ],
        ])->assertStatus(201);

        $r = $this->getJson('/api/v1/accounts/balance-sheet');
        $r->assertOk()
            ->assertJsonPath('data.assets', '1000.00')
            ->assertJsonPath('data.equity', '1000.00')
            ->assertJsonPath('data.balanced', true);
    }

    public function test_cash_flow_computes_net(): void
    {
        $this->accounts();
        $admin = $this->user('admin');
        AccountService::post('CASH', 'debit', 5000, now()->toDateString(), 'Sales', 'S-1', $admin->id);
        AccountService::post('CASH', 'credit', 200, now()->toDateString(), 'Expense', 'E-1', $admin->id);

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/accounts/cash-flow')
            ->assertOk()
            ->assertJsonPath('data.inflows', '5000.00')
            ->assertJsonPath('data.outflows', '200.00')
            ->assertJsonPath('data.net', '4800.00');
    }

    public function test_fiscal_period_open_and_close(): void
    {
        Sanctum::actingAs($this->user('admin'));

        $this->postJson('/api/v1/fiscal-periods', [
            'name' => 'FY 2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
        ])->assertStatus(201)->assertJsonPath('data.status', 'open');

        // Only one open period at a time.
        $this->postJson('/api/v1/fiscal-periods', [
            'name' => 'FY 2027', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31',
        ])->assertStatus(422);

        $period = FiscalPeriod::first();
        $this->postJson("/api/v1/fiscal-periods/{$period->id}/close")
            ->assertOk()
            ->assertJsonPath('data.status', 'closed');

        // Now a new period may open.
        $this->postJson('/api/v1/fiscal-periods', [
            'name' => 'FY 2027', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31',
        ])->assertStatus(201);
    }

    public function test_cashier_cannot_post_journal(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/journal-entries', [
            'date' => now()->toDateString(),
            'lines' => [['account_id' => 1, 'debit' => 1], ['account_id' => 2, 'credit' => 1]],
        ])->assertStatus(403);
    }
}
