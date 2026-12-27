<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Bulk payment endpoints must post the same double-entry as their single-item
 * counterparts. Before the fix `bulkCollect` / `bulkPay` / `recordPayment`
 * moved the customer/supplier ledger but wrote NOTHING to the general ledger,
 * so AR/AP drifted from the cash/AP accounts on every bulk payment.
 */
class BulkPaymentLedgerTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::create([
            'name' => 'Admin',
            'email' => 'admin-'.substr(md5(uniqid('', true)), 0, 16).'@bulkpay.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'status' => 'active',
        ]);
    }

    public function test_bulk_customer_collection_posts_double_entry(): void
    {
        Sanctum::actingAs($this->user());
        $customer = Customer::create([
            'name' => 'Bulk Customer',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'balance' => 500,
        ]);

        $this->postJson('/api/v1/customers/bulk-collect', [
            'ids' => [$customer->id],
            'mode' => 'partial',
            'amount' => 200,
        ])->assertOk();

        // The customer ledger moved…
        $this->assertSame(300.0, (float) $customer->fresh()->balance);
        // …and the general ledger moved with it (cash in, receivable down).
        $cash = Account::where('code', 'CASH')->first();
        $ar = Account::where('code', 'AR')->first();
        $this->assertDatabaseHas('account_transactions', ['account_id' => $cash->id, 'type' => 'debit', 'amount' => '200.00']);
        $this->assertDatabaseHas('account_transactions', ['account_id' => $ar->id, 'type' => 'credit', 'amount' => '200.00']);
    }

    public function test_single_supplier_payment_posts_double_entry(): void
    {
        Sanctum::actingAs($this->user());
        $supplier = Supplier::create([
            'name' => 'Single Supplier',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'payable' => 400,
        ]);

        $this->postJson("/api/v1/suppliers/{$supplier->id}/payments", [
            'amount' => 150,
        ])->assertStatus(201);

        $this->assertSame(250.0, (float) $supplier->fresh()->payable);
        $ap = Account::where('code', 'AP')->first();
        $cash = Account::where('code', 'CASH')->first();
        $this->assertDatabaseHas('account_transactions', ['account_id' => $ap->id, 'type' => 'debit', 'amount' => '150.00']);
        $this->assertDatabaseHas('account_transactions', ['account_id' => $cash->id, 'type' => 'credit', 'amount' => '150.00']);
    }
}
