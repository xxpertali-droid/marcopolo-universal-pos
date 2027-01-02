<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AgingReportTest extends TestCase
{
    use RefreshDatabase;

    private ?User $adminUser = null;

    private function admin(): User
    {
        return $this->adminUser ??= User::create([
            'name' => 'Admin', 'email' => 'admin-aging@example.com', 'phone' => '+10000001401',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function customerWithEntries(float $balance, array $entries): Customer
    {
        $c = Customer::create(['name' => 'Cust '.rand(100, 999), 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16), 'balance' => $balance]);
        foreach ($entries as $e) {
            DB::table('customer_ledger_entries')->insert([
                'customer_id' => $c->id, 'type' => $e['type'], 'amount' => $e['amount'],
                'balance_after' => $e['balance_after'], 'created_at' => $e['date'],
                'updated_at' => $e['date'],
            ]);
        }

        return $c;
    }

    public function test_receivables_are_aged_by_fifo(): void
    {
        $admin = $this->admin();
        // One sale 100 days ago (should fall in 90+), one sale 20 days ago (current).
        $this->customerWithEntries(150, [
            ['type' => 'sale', 'amount' => 100, 'balance_after' => 100, 'date' => now()->subDays(100)],
            ['type' => 'sale', 'amount' => 50, 'balance_after' => 150, 'date' => now()->subDays(20)],
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/reports/aging')
            ->assertOk()
            ->assertJsonPath('data.receivables.totals.total', 150)
            ->assertJsonPath('data.receivables.totals.current', 50)
            ->assertJsonPath('data.receivables.totals.days_90_plus', 100);
    }

    public function test_payment_consumes_oldest_invoice_first(): void
    {
        $admin = $this->admin();
        // Sale 100 days ago for 100, sale 20 days ago for 100, then a payment of 50.
        // FIFO: the 50 payment covers part of the OLDEST (100-day) invoice →
        // 50 stays in 90+, 100 stays current.
        $this->customerWithEntries(150, [
            ['type' => 'sale', 'amount' => 100, 'balance_after' => 100, 'date' => now()->subDays(100)],
            ['type' => 'sale', 'amount' => 100, 'balance_after' => 200, 'date' => now()->subDays(20)],
            ['type' => 'payment', 'amount' => 50, 'balance_after' => 150, 'date' => now()->subDays(5)],
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/reports/aging')
            ->assertOk()
            ->assertJsonPath('data.receivables.rows.0.days_90_plus', 50)
            ->assertJsonPath('data.receivables.rows.0.current', 100)
            ->assertJsonPath('data.receivables.rows.0.total', 150);
    }

    public function test_payables_are_aged(): void
    {
        $admin = $this->admin();
        $s = Supplier::create(['name' => 'Sup '.rand(100, 999), 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16), 'payable' => 80]);
        DB::table('supplier_ledger_entries')->insert([
            'supplier_id' => $s->id, 'type' => 'purchase', 'amount' => 80,
            'balance_after' => 80, 'created_at' => now()->subDays(45), 'updated_at' => now()->subDays(45),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/reports/aging')
            ->assertOk()
            ->assertJsonPath('data.payables.totals.total', 80)
            ->assertJsonPath('data.payables.rows.0.days_31_60', 80);
    }

    public function test_aging_is_scoped_to_the_active_business(): void
    {
        Setting::set('business_type', 'restaurant');
        $admin = $this->admin();

        // Active-business customer with 100 outstanding.
        $mine = Customer::create(['name' => 'Mine', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16), 'balance' => 100, 'business_type' => 'restaurant']);
        DB::table('customer_ledger_entries')->insert([
            'customer_id' => $mine->id, 'type' => 'sale', 'amount' => 100, 'balance_after' => 100,
            'created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10),
        ]);

        // Other-business customer with 500 outstanding — must be excluded.
        $theirs = Customer::create(['name' => 'Theirs', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16), 'balance' => 500, 'business_type' => 'grocery']);
        DB::table('customer_ledger_entries')->insert([
            'customer_id' => $theirs->id, 'type' => 'sale', 'amount' => 500, 'balance_after' => 500,
            'created_at' => now()->subDays(10), 'updated_at' => now()->subDays(10),
        ]);

        // Other-business supplier payable — must be excluded.
        $otherSupplier = Supplier::create(['name' => 'Other Sup', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16), 'payable' => 700, 'business_type' => 'grocery']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/reports/aging')
            ->assertOk()
            ->assertJsonPath('data.receivables.totals.total', 100)
            ->assertJsonPath('data.payables.totals.total', 0);
    }

    public function test_aging_is_admin_only(): void
    {
        $cashier = User::create([
            'name' => 'Cashier', 'email' => 'cashier-aging@example.com', 'phone' => '+10000001402',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/v1/reports/aging')
            ->assertStatus(403);
    }
}
