<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Supplier;
use App\Models\SupplierPaymentBatch;
use App\Models\User;
use App\Services\AccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Bulk supplier payment processing (POST /supplier-bulk-payments).
 *
 * Verifies the accounting integrity invariant: for every batch, the total paid
 * equals the sum of the item amounts, the CASH/BANK credit equals that total,
 * AP is debited per supplier, and each supplier's payable + ledger balance move
 * by exactly the amount paid — nothing is ever deducted without the matching
 * accounting entry in the same transaction.
 */
class SupplierBulkPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        AccountService::ensureSystemAccounts();
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-bsp@test.local', 'phone' => '+1000000101',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function supplier(string $name, float $payable, ?string $phone = null): Supplier
    {
        return Supplier::create([
            'name' => $name,
            'phone' => $phone ?: '+1'.substr(md5(uniqid('', true)), 0, 10),
            'payable' => $payable,
        ]);
    }

    private function seedLedger(Supplier $s, float $amount, ?int $userId = null): void
    {
        $s->ledgerEntries()->create([
            'type' => 'purchase',
            'amount' => $amount,
            'balance_after' => $s->payable,
            'reference' => 'PUR-'.$s->id.'-'.uniqid(),
            'description' => 'Seed purchase',
            'user_id' => $userId,
        ]);
    }

    public function test_bulk_payment_settles_multiple_suppliers_atomically(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $s1 = $this->supplier('Alpha Co.', 1000, '+1000000201');
        $s2 = $this->supplier('Beta Traders', 500, '+1000000202');
        $s3 = $this->supplier('Gamma Foods', 250, '+1000000203');
        $this->seedLedger($s1, 1000, $admin->id);
        $this->seedLedger($s2, 500, $admin->id);
        $this->seedLedger($s3, 250, $admin->id);

        $r = $this->postJson('/api/v1/supplier-bulk-payments', [
            'payments' => [
                ['supplier_id' => $s1->id, 'amount' => 1000],
                ['supplier_id' => $s2->id, 'amount' => 300],
                ['supplier_id' => $s3->id, 'amount' => 250],
            ],
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
            'reference_number' => 'REF-BULK-1',
            'idempotency_key' => 'bulk-'.uniqid(),
        ]);

        $r->assertStatus(201)
            ->assertJson(['success' => true])
            ->assertJsonPath('data.total_amount', '1550.00')
            ->assertJsonPath('data.supplier_count', 3);

        $batch = SupplierPaymentBatch::first();
        $this->assertNotNull($batch);
        $this->assertSame('1550.00', (string) $batch->total_amount);

        // Supplier balances updated correctly.
        $this->assertSame('0.00', (string) $s1->fresh()->payable);
        $this->assertSame('200.00', (string) $s2->fresh()->payable);
        $this->assertSame('0.00', (string) $s3->fresh()->payable);

        // Per-supplier ledger entries recorded.
        $this->assertDatabaseHas('supplier_ledger_entries', ['supplier_id' => $s1->id, 'type' => 'payment', 'amount' => '1000.00', 'balance_after' => '0.00']);
        $this->assertDatabaseHas('supplier_ledger_entries', ['supplier_id' => $s2->id, 'type' => 'payment', 'amount' => '300.00', 'balance_after' => '200.00']);
        $this->assertDatabaseHas('supplier_ledger_entries', ['supplier_id' => $s3->id, 'type' => 'payment', 'amount' => '250.00', 'balance_after' => '0.00']);

        // Accounting integrity: AP debit + CASH credit, both exactly the batch total.
        $cash = AccountService::account('CASH');
        $ap = AccountService::account('AP');
        $this->assertSame('1550.00', (string) $cash->transactions()->where('type', 'credit')->sum('amount'));
        $this->assertSame('1550.00', (string) $ap->transactions()->where('type', 'debit')->sum('amount'));

        // Batch items each carry their own transaction reference.
        $this->assertDatabaseCount('supplier_payment_batch_items', 3);
        $this->assertDatabaseHas('supplier_payment_batch_items', ['supplier_id' => $s1->id, 'amount_paid' => '1000.00', 'remaining_after' => '0.00', 'status' => 'completed']);
        $this->assertDatabaseHas('supplier_payment_batch_items', ['supplier_id' => $s2->id, 'amount_paid' => '300.00', 'remaining_after' => '200.00', 'status' => 'partial']);
    }

    public function test_batch_status_is_partial_when_any_supplier_is_partially_paid(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $s1 = $this->supplier('Partial Co.', 100, '+1000000301');
        $s2 = $this->supplier('Full Co.', 100, '+1000000302');
        $this->seedLedger($s1, 100, $admin->id);
        $this->seedLedger($s2, 100, $admin->id);

        $r = $this->postJson('/api/v1/supplier-bulk-payments', [
            'payments' => [
                ['supplier_id' => $s1->id, 'amount' => 40],
                ['supplier_id' => $s2->id, 'amount' => 100],
            ],
            'payment_method' => 'bank_transfer',
            'payment_date' => now()->toDateString(),
        ]);

        $r->assertStatus(201)->assertJsonPath('data.status', 'partial');
        $this->assertSame('partial', SupplierPaymentBatch::first()->status);
        $this->assertSame('60.00', (string) $s1->fresh()->payable);
        $this->assertSame('0.00', (string) $s2->fresh()->payable);
    }

    public function test_idempotency_key_prevents_duplicate_submission(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $s1 = $this->supplier('Idem Co.', 100, '+1000000401');
        $this->seedLedger($s1, 100, $admin->id);

        $payload = [
            'payments' => [['supplier_id' => $s1->id, 'amount' => 100]],
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
            'idempotency_key' => 'idem-key-'.uniqid(),
        ];

        $first = $this->postJson('/api/v1/supplier-bulk-payments', $payload);
        $first->assertStatus(201);

        $second = $this->postJson('/api/v1/supplier-bulk-payments', $payload);
        $second->assertStatus(201)
            ->assertJsonPath('data.batch_reference', $first->json('data.batch_reference'));

        $this->assertDatabaseCount('supplier_payment_batches', 1);
        $this->assertSame('0.00', (string) $s1->fresh()->payable);
        $this->assertSame(1, $s1->ledgerEntries()->where('type', 'payment')->count());
    }

    public function test_overpayment_is_rejected(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $s1 = $this->supplier('Over Co.', 50, '+1000000501');
        $this->seedLedger($s1, 50, $admin->id);

        $r = $this->postJson('/api/v1/supplier-bulk-payments', [
            'payments' => [['supplier_id' => $s1->id, 'amount' => 100]],
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
        ]);

        $r->assertStatus(422);
        $this->assertDatabaseCount('supplier_payment_batches', 0);
        $this->assertSame('50.00', (string) $s1->fresh()->payable);
        // No ledger/GL entries on failure.
        $this->assertSame(0, $s1->ledgerEntries()->where('type', 'payment')->count());
    }

    public function test_invalid_supplier_id_is_rejected(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $r = $this->postJson('/api/v1/supplier-bulk-payments', [
            'payments' => [['supplier_id' => 999999, 'amount' => 10]],
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
        ]);

        $r->assertStatus(422);
        $this->assertDatabaseCount('supplier_payment_batches', 0);
    }

    public function test_duplicate_supplier_in_batch_is_rejected(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $s1 = $this->supplier('Dup Co.', 100, '+1000000601');
        $this->seedLedger($s1, 100, $admin->id);

        $r = $this->postJson('/api/v1/supplier-bulk-payments', [
            'payments' => [
                ['supplier_id' => $s1->id, 'amount' => 30],
                ['supplier_id' => $s1->id, 'amount' => 30],
            ],
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
        ]);

        $r->assertStatus(422);
        $this->assertDatabaseCount('supplier_payment_batches', 0);
        $this->assertSame('100.00', (string) $s1->fresh()->payable);
    }

    public function test_cross_business_supplier_is_rejected(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        \App\Models\Setting::set('business_type', 'retail');

        $foreign = $this->supplier('Foreign Co.', 100, '+1000000701');
        $foreign->update(['business_type' => 'grocery']);
        $this->seedLedger($foreign, 100, $admin->id);

        $r = $this->postJson('/api/v1/supplier-bulk-payments', [
            'payments' => [['supplier_id' => $foreign->id, 'amount' => 100]],
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
        ]);

        // A supplier explicitly tagged with another business type is rejected,
        // so business A can never pay business B's supplier by guessing an ID.
        $r->assertStatus(422);
        $this->assertDatabaseCount('supplier_payment_batches', 0);
        $this->assertSame('100.00', (string) $foreign->fresh()->payable);
    }

    public function test_payables_feed_is_scoped_to_active_business(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        \App\Models\Setting::set('business_type', 'retail');

        // A supplier owned by the active business type.
        $owned = $this->supplier('Owned Co.', 100, '+1000001101');
        $owned->update(['business_type' => 'retail']);
        $this->seedLedger($owned, 100, $admin->id);

        // A supplier explicitly tagged with another business type must NOT leak
        // into the bulk-payment payables feed (the modal the user selects from).
        $foreign = $this->supplier('Foreign Feed Co.', 100, '+1000001102');
        $foreign->update(['business_type' => 'grocery']);
        $this->seedLedger($foreign, 100, $admin->id);

        $r = $this->getJson('/api/v1/supplier-bulk-payments');
        $r->assertStatus(200);

        $ids = collect($r->json('data.suppliers'))->pluck('id')->all();
        $this->assertContains($owned->id, $ids);
        $this->assertNotContains($foreign->id, $ids);

        // Grouped view must not leak the foreign supplier either.
        $groupIds = collect($r->json('data.groups'))->flatMap(fn ($g) => collect($g['suppliers'])->pluck('id'))->all();
        $this->assertNotContains($foreign->id, $groupIds);
    }

    public function test_history_and_receipt_endpoints(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $s1 = $this->supplier('Hist Co.', 100, '+1000000801');
        $this->seedLedger($s1, 100, $admin->id);

        $this->postJson('/api/v1/supplier-bulk-payments', [
            'payments' => [['supplier_id' => $s1->id, 'amount' => 100]],
            'payment_method' => 'jazzcash',
            'payment_date' => now()->toDateString(),
            'reference_number' => 'REF-HIST',
        ])->assertStatus(201);

        $batch = SupplierPaymentBatch::first();

        $this->getJson('/api/v1/supplier-bulk-payments/history')
            ->assertStatus(200)
            ->assertJsonPath('data.items.0.batch_reference', $batch->batch_reference);

        $this->getJson("/api/v1/supplier-bulk-payments/{$batch->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.batch_reference', $batch->batch_reference)
            ->assertJsonPath('data.items.0.supplier_id', $s1->id);

        $this->getJson("/api/v1/supplier-bulk-payments/{$batch->id}/receipt")
            ->assertStatus(200)
            ->assertJsonPath('data.batch.batch_reference', $batch->batch_reference)
            ->assertJsonCount(1, 'data.items');
    }

    public function test_cashier_is_blocked(): void
    {
        $cashier = User::create([
            'name' => 'Cashier', 'email' => 'cashier-bsp@test.local', 'phone' => '+1000000901',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
        Sanctum::actingAs($cashier);

        $this->postJson('/api/v1/supplier-bulk-payments', [
            'payments' => [['supplier_id' => 1, 'amount' => 10]],
            'payment_method' => 'cash',
            'payment_date' => now()->toDateString(),
        ])->assertStatus(403);
    }

    public function test_existing_individual_payment_still_works(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $s1 = $this->supplier('Indiv Co.', 100, '+1000001001');
        $this->seedLedger($s1, 100, $admin->id);

        $r = $this->postJson("/api/v1/suppliers/{$s1->id}/payments", [
            'amount' => 100,
            'description' => 'Individual payment',
        ]);

        $r->assertStatus(201);
        $this->assertSame('0.00', (string) $s1->fresh()->payable);
        $this->assertDatabaseHas('supplier_ledger_entries', ['supplier_id' => $s1->id, 'type' => 'payment', 'amount' => '100.00']);
    }
}
