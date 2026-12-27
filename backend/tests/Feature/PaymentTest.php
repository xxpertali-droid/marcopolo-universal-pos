<?php

namespace Tests\Feature;

use App\Models\PaymentMethod;
use App\Models\PosOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@pay.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function methods(): array
    {
        return [
            'cash' => PaymentMethod::create(['name' => 'Cash', 'code' => 'cash', 'is_cash' => true])->id,
            'card' => PaymentMethod::create(['name' => 'Card', 'code' => 'card', 'is_cash' => false])->id,
            'bank' => PaymentMethod::create(['name' => 'Bank Transfer', 'code' => 'bank_transfer', 'is_cash' => false])->id,
        ];
    }

    private function order(float $total, string $status = 'paid'): PosOrder
    {
        return PosOrder::create([
            'order_number' => 'POS-'.substr(md5(uniqid('', true)), 0, 16), 'user_id' => $this->user('cashier')->id,
            'subtotal' => $total, 'tax' => 0, 'total' => $total, 'paid_amount' => $total,
            'payment_method' => 'card', 'status' => $status,
        ]);
    }

    public function test_cashier_can_record_split_payment(): void
    {
        $m = $this->methods();
        $order = $this->order(100.00);

        Sanctum::actingAs($this->user('cashier'));
        $this->postJson("/api/v1/orders/{$order->id}/payments", [
            'payments' => [
                ['method_id' => $m['cash'], 'amount' => 60],
                ['method_id' => $m['card'], 'amount' => 40],
            ],
        ])->assertStatus(201)->assertJsonCount(2, 'data');

        $this->assertDatabaseCount('payments', 2);
        // The order reflects the split allocation (cash is the dominant method).
        $this->assertSame('cash', $order->fresh()->payment_method);
    }

    public function test_payment_lines_must_settle_total_exactly(): void
    {
        $m = $this->methods();
        $order = $this->order(100.00);

        Sanctum::actingAs($this->user('cashier'));
        $this->postJson("/api/v1/orders/{$order->id}/payments", [
            'payments' => [
                ['method_id' => $m['cash'], 'amount' => 50],
            ],
        ])->assertStatus(422);

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_change_is_supported(): void
    {
        $m = $this->methods();
        $order = $this->order(100.00);

        Sanctum::actingAs($this->user('cashier'));
        $this->postJson("/api/v1/orders/{$order->id}/payments", [
            'payments' => [
                ['method_id' => $m['cash'], 'amount' => 100, 'change' => 0],
                ['method_id' => $m['bank'], 'amount' => 100, 'change' => 100],
            ],
        ])->assertStatus(201);
    }

    public function test_payment_on_refunded_order_rejected(): void
    {
        $m = $this->methods();
        $order = $this->order(100.00, 'refunded');

        Sanctum::actingAs($this->user('cashier'));
        $this->postJson("/api/v1/orders/{$order->id}/payments", [
            'payments' => [['method_id' => $m['cash'], 'amount' => 100]],
        ])->assertStatus(422);
    }

    /**
     * The standalone payment endpoint posts the double-entry journal for the
     * tenders (it does not rely on the order-creation path, which is not run for
     * an already-created order). Debit cash/bank per tender, credit SALES.
     */
    public function test_standalone_payment_posts_balanced_ledger(): void
    {
        $m = $this->methods();
        $order = $this->order(100.00);

        Sanctum::actingAs($this->user('cashier'));
        $this->postJson("/api/v1/orders/{$order->id}/payments", [
            'payments' => [
                ['method_id' => $m['cash'], 'amount' => 60],
                ['method_id' => $m['card'], 'amount' => 40],
            ],
        ])->assertStatus(201);

        // CASH debit 60 + BANK debit 40 = SALES credit 100 (balanced).
        $tx = \App\Models\AccountTransaction::where('reference', $order->order_number)->get();
        $byAccount = $tx->groupBy(fn ($t) => $t->account->code.'|'.$t->type)
            ->map(fn ($g) => round($g->sum('amount'), 2));

        $this->assertEquals(60, $byAccount['CASH|debit']);
        $this->assertEquals(40, $byAccount['BANK|debit']);
        $this->assertEquals(100, $byAccount['SALES|credit']);

        $debits = $tx->where('type', 'debit')->sum('amount');
        $credits = $tx->where('type', 'credit')->sum('amount');
        $this->assertEquals($debits, $credits, 'Journal must balance');
    }

    /**
     * Idempotency: an order whose sale was already posted to the ledger (the
     * POST /orders path posts under the order number) must NOT be re-posted by
     * the standalone payment endpoint — otherwise revenue is double-counted.
     */
    public function test_standalone_payment_does_not_double_post_an_already_journaled_order(): void
    {
        $m = $this->methods();
        $order = $this->order(100.00);

        // Simulate the sale already journaled at order creation.
        \App\Services\AccountService::post('CASH', 'debit', 100, now()->toDateString(), 'Sale', $order->order_number);
        \App\Services\AccountService::post('SALES', 'credit', 100, now()->toDateString(), 'Sale', $order->order_number);
        $before = \App\Models\AccountTransaction::where('reference', $order->order_number)->count();

        Sanctum::actingAs($this->user('cashier'));
        $this->postJson("/api/v1/orders/{$order->id}/payments", [
            'payments' => [['method_id' => $m['cash'], 'amount' => 100]],
        ])->assertStatus(201);

        $this->assertSame($before, \App\Models\AccountTransaction::where('reference', $order->order_number)->count());
    }

    public function test_methods_endpoint(): void
    {
        $this->methods();
        Sanctum::actingAs($this->user('cashier'));
        $this->getJson('/api/v1/payments/methods')->assertOk()->assertJsonCount(3, 'data');
    }

    public function test_order_payments_endpoint(): void
    {
        $m = $this->methods();
        $order = $this->order(100.00);

        Sanctum::actingAs($this->user('cashier'));
        $this->postJson("/api/v1/orders/{$order->id}/payments", [
            'payments' => [['method_id' => $m['cash'], 'amount' => 100]],
        ])->assertStatus(201);

        $this->getJson("/api/v1/orders/{$order->id}/payments")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.net_amount', '100.00');
    }
}
