<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Verification of the financial bulk actions (bulk supplier payment and bulk
 * customer collection) added to the shared HandlesBulkActions trait.
 *
 * Covers:
 *   - full settlement mode (pays the entire outstanding payable / balance)
 *   - partial payment mode (fixed amount per record)
 *   - zero-balance records are skipped, not failed
 *   - over-payment is clamped to the outstanding amount (never over-pays)
 *   - business-type isolation (a foreign record aborts the whole batch)
 *   - idempotency (request_id replay returns the original result)
 *   - the transaction leaves supplier/customer balances correct
 */
class BulkFinancialActionTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'fin@bulk.local', 'phone' => '+1000000005',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function setBusiness(string $type): void
    {
        Setting::set('business_type', $type);
    }

    private function supplier(string $name, string $type, float $payable): Supplier
    {
        return Supplier::create([
            'name' => $name,
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'email' => null,
            'address' => null,
            'payable' => $payable,
            'business_type' => $type,
        ]);
    }

    private function customer(string $name, string $type, float $balance): Customer
    {
        return Customer::create([
            'name' => $name,
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'email' => null,
            'address' => null,
            'balance' => $balance,
            'business_type' => $type,
        ]);
    }

    public function test_bulk_full_supplier_payment(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->supplier('Supplier A', 'retail', 500);
        $b = $this->supplier('Supplier B', 'retail', 250);

        $res = $this->postJson('/api/v1/suppliers/bulk-pay', [
            'ids' => [$a->id, $b->id],
            'mode' => 'full',
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $res->assertJsonPath('data.processed', 2);
        $this->assertEquals(0.0, (float) $a->fresh()->payable);
        $this->assertEquals(0.0, (float) $b->fresh()->payable);

        // Each supplier got a ledger entry.
        $this->assertDatabaseHas('supplier_ledger_entries', ['supplier_id' => $a->id, 'type' => 'payment', 'amount' => 500]);
        $this->assertDatabaseHas('supplier_ledger_entries', ['supplier_id' => $b->id, 'type' => 'payment', 'amount' => 250]);
    }

    public function test_bulk_partial_supplier_payment(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->supplier('Supplier A', 'retail', 500);

        $res = $this->postJson('/api/v1/suppliers/bulk-pay', [
            'ids' => [$a->id],
            'mode' => 'partial',
            'amount' => 200,
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $res->assertJsonPath('data.processed', 1);
        $res->assertJsonPath('data.total_amount', 200);
        $this->assertEquals(300.0, (float) $a->fresh()->payable);
    }

    public function test_bulk_payment_never_overpays(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->supplier('Supplier A', 'retail', 100);

        // Request 500 against a 100 payable — clamped to 100.
        $res = $this->postJson('/api/v1/suppliers/bulk-pay', [
            'ids' => [$a->id],
            'mode' => 'partial',
            'amount' => 500,
        ]);

        $res->assertOk();
        $this->assertEquals(0.0, (float) $a->fresh()->payable);
    }

    public function test_bulk_payment_skips_zero_balance(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->supplier('Supplier A', 'retail', 0);
        $b = $this->supplier('Supplier B', 'retail', 150);

        $res = $this->postJson('/api/v1/suppliers/bulk-pay', [
            'ids' => [$a->id, $b->id],
            'mode' => 'full',
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $res->assertJsonPath('data.processed', 1);
        $this->assertCount(1, $res->json('data.skipped'));
        $this->assertEquals(0.0, (float) $b->fresh()->payable);
    }

    public function test_bulk_full_customer_collection(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->customer('Customer A', 'retail', 300);
        $b = $this->customer('Customer B', 'retail', 120);

        $res = $this->postJson('/api/v1/customers/bulk-collect', [
            'ids' => [$a->id, $b->id],
            'mode' => 'full',
        ]);

        $res->assertOk()->assertJsonPath('success', true);
        $res->assertJsonPath('data.processed', 2);
        $this->assertEquals(0.0, (float) $a->fresh()->balance);
        $this->assertEquals(0.0, (float) $b->fresh()->balance);
    }

    public function test_bulk_partial_customer_collection(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->customer('Customer A', 'retail', 300);

        $res = $this->postJson('/api/v1/customers/bulk-collect', [
            'ids' => [$a->id],
            'mode' => 'partial',
            'amount' => 100,
        ]);

        $res->assertOk()->assertJsonPath('data.processed', 1);
        $this->assertEquals(200.0, (float) $a->fresh()->balance);
    }

    public function test_bulk_collection_never_overcollects(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->customer('Customer A', 'retail', 50);

        $res = $this->postJson('/api/v1/customers/bulk-collect', [
            'ids' => [$a->id],
            'mode' => 'partial',
            'amount' => 999,
        ]);

        $res->assertOk();
        $this->assertEquals(0.0, (float) $a->fresh()->balance);
    }

    public function test_bulk_financial_rejects_foreign_business(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $own = $this->supplier('Own', 'retail', 100);
        $foreign = $this->supplier('Foreign', 'restaurant', 100);

        $res = $this->postJson('/api/v1/suppliers/bulk-pay', [
            'ids' => [$own->id, $foreign->id],
            'mode' => 'full',
        ]);

        $res->assertStatus(403)->assertJsonPath('success', false);
        // Neither was touched — the whole batch aborts.
        $this->assertEquals(100.0, (float) $own->fresh()->payable);
        $this->assertEquals(100.0, (float) $foreign->fresh()->payable);
    }

    public function test_bulk_financial_is_idempotent(): void
    {
        $this->setBusiness('retail');
        $admin = $this->admin();
        Sanctum::actingAs($admin, ['*']);

        $a = $this->supplier('Supplier A', 'retail', 500);
        $rid = 'rid-'.uniqid();

        $first = $this->postJson('/api/v1/suppliers/bulk-pay', [
            'ids' => [$a->id], 'mode' => 'full', 'request_id' => $rid,
        ]);
        $first->assertOk();

        $second = $this->postJson('/api/v1/suppliers/bulk-pay', [
            'ids' => [$a->id], 'mode' => 'full', 'request_id' => $rid,
        ]);
        $second->assertOk();
        // Replay returns the same processed count and does NOT double-apply.
        $this->assertEquals(0.0, (float) $a->fresh()->payable);
        $this->assertSame($first->json('data.processed'), $second->json('data.processed'));
    }
}
