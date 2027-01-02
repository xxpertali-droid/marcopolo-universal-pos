<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\PosOrder;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\SupplierPaymentBatch;
use App\Models\SupplierPaymentBatchItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Sweep regression tests for the "remaining controllers" business-type pass:
 * every read/report surface that queries a business_type-bearing parent through
 * a child table (ledger entries, payment batches, purchases) must be scoped to
 * the ACTIVE business type. A client in business A must never see, read or
 * mutate business B's payments, khata, purchases or bulk-payment batches.
 */
class CrossBusinessReportSweepTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'retail';
    private const B = 'restaurant';

    private function setBusiness(string $type): void
    {
        Setting::set('business_type', $type);
    }

    private function user(string $role = 'admin', string $email = 'sweep@test.local'): User
    {
        return User::create([
            'name' => ucfirst($role).' User',
            'email' => $email,
            'phone' => '+1'.substr(md5($email), 0, 9),
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function category(string $type): Category
    {
        return Category::create([
            'name' => 'Cat-'.$type.'-'.substr(md5(uniqid('', true)), 0, 12),
            'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16),
            'business_type' => $type,
        ]);
    }

    private function product(string $type, int $stock = 10): Product
    {
        return Product::create([
            'category_id' => $this->category($type)->id,
            'name' => 'Product-'.$type.'-'.substr(md5(uniqid('', true)), 0, 12),
            'sku' => 'SKU-'.strtoupper(substr($type, 0, 3)).substr(md5(uniqid('', true)), 0, 16),
            'barcode' => '4000000000'.substr(md5(uniqid('', true)), 0, 6),
            'selling_price' => 100,
            'purchase_price' => 50,
            'stock_quantity' => $stock,
            'low_stock_threshold' => 1,
            'is_active' => true,
            'business_type' => $type,
        ]);
    }

    private function customer(string $type, string $name = null): Customer
    {
        return Customer::create([
            'name' => $name ?? 'Customer-'.$type.'-'.substr(md5(uniqid('', true)), 0, 12),
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 9),
            'email' => 'c'.substr(md5(uniqid('', true)), 0, 12).'@test.local',
            'business_type' => $type,
        ]);
    }

    private function supplier(string $type, string $name = null): Supplier
    {
        return Supplier::create([
            'name' => $name ?? 'Supplier-'.$type.'-'.substr(md5(uniqid('', true)), 0, 12),
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 9),
            'business_type' => $type,
        ]);
    }

    // ---- /payments (combined history) must not leak another business ----

    public function test_payment_history_is_scoped_to_active_business(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'ph@test.local');
        $mine = $this->customer(self::A, 'Mine');
        $theirs = $this->customer(self::B, 'Theirs');

        $mine->receivePayment(50, 'PAY-MINE', 'Mine payment', $admin->id);
        $theirs->receivePayment(70, 'PAY-THEIRS', 'Theirs payment', $admin->id);

        Sanctum::actingAs($admin);
        $rows = $this->getJson('/api/v1/payments')->assertOk()->json('data');

        $parties = collect($rows)->pluck('party')->all();
        $this->assertContains('Mine', $parties);
        $this->assertNotContains('Theirs', $parties);
    }

    public function test_payment_history_scopes_supplier_payments_too(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'ph2@test.local');
        $mine = $this->supplier(self::A, 'Sup Mine');
        $theirs = $this->supplier(self::B, 'Sup Theirs');

        $mine->paySupplier(30, 'PAY-SUP-MINE', 'Mine supplier payment', $admin->id);
        $theirs->paySupplier(40, 'PAY-SUP-THEIRS', 'Theirs supplier payment', $admin->id);

        Sanctum::actingAs($admin);
        $rows = $this->getJson('/api/v1/payments')->assertOk()->json('data');

        $parties = collect($rows)->pluck('party')->all();
        $this->assertContains('Sup Mine', $parties);
        $this->assertNotContains('Sup Theirs', $parties);
    }

    // ---- Dashboard recent-payments must not leak another business ----

    public function test_dashboard_recent_payments_are_scoped(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'dp@test.local');
        $mine = $this->customer(self::A, 'Dash Mine');
        $theirs = $this->customer(self::B, 'Dash Theirs');

        $mine->receivePayment(20, 'PAY-DASH-MINE', 'Mine', $admin->id);
        $theirs->receivePayment(30, 'PAY-DASH-THEIRS', 'Theirs', $admin->id);

        Sanctum::actingAs($admin);
        $r = $this->getJson('/api/v1/stats')->assertOk();
        $recent = collect($r->json('data.recent_transactions') ?? [])->pluck('party')->all();
        $this->assertContains('Dash Mine', $recent);
        $this->assertNotContains('Dash Theirs', $recent);
    }

    // ---- Khata statement must refuse another business's customer ----

    public function test_business_a_cannot_read_business_b_khata_statement(): void
    {
        $this->setBusiness('grocery');
        $admin = $this->user('admin', 'kh@test.local');
        $theirs = $this->customer(self::B, 'Khata Theirs');
        $theirs->receivePayment(10, 'PAY-K', 'Seed', $admin->id);

        Sanctum::actingAs($admin);
        $this->getJson("/api/v1/grocery/khata/{$theirs->id}/statement?month=".now()->format('Y-m'))
            ->assertStatus(403);
    }

    public function test_business_a_can_read_own_khata_statement(): void
    {
        $this->setBusiness('grocery');
        $admin = $this->user('admin', 'kh2@test.local');
        $mine = $this->customer('grocery', 'Khata Mine');
        $mine->receivePayment(10, 'PAY-K2', 'Seed', $admin->id);

        Sanctum::actingAs($admin);
        $this->getJson("/api/v1/grocery/khata/{$mine->id}/statement?month=".now()->format('Y-m'))
            ->assertOk();
    }

    // ---- Bulk supplier payment batches must not leak another business ----

    public function test_batch_history_is_scoped_to_active_business(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'bh@test.local');
        $mine = $this->supplier(self::A, 'Batch Mine');
        $theirs = $this->supplier(self::B, 'Batch Theirs');

        $myBatch = SupplierPaymentBatch::create([
            'batch_reference' => 'BATCH-'.substr(md5(uniqid('', true)), 0, 12),
            'user_id' => $admin->id, 'payment_method' => 'cash',
            'total_amount' => 50, 'status' => 'completed', 'payment_date' => now()->toDateString(),
            'supplier_count' => 1,
        ]);
        SupplierPaymentBatchItem::create(['batch_id' => $myBatch->id, 'supplier_id' => $mine->id, 'amount_paid' => 50, 'outstanding_before' => 50, 'remaining_after' => 0]);

        $theirBatch = SupplierPaymentBatch::create([
            'batch_reference' => 'BATCH-'.substr(md5(uniqid('', true)), 0, 12),
            'user_id' => $admin->id, 'payment_method' => 'cash',
            'total_amount' => 40, 'status' => 'completed', 'payment_date' => now()->toDateString(),
            'supplier_count' => 1,
        ]);
        SupplierPaymentBatchItem::create(['batch_id' => $theirBatch->id, 'supplier_id' => $theirs->id, 'amount_paid' => 40, 'outstanding_before' => 40, 'remaining_after' => 0]);

        Sanctum::actingAs($admin);
        $rows = $this->getJson('/api/v1/supplier-bulk-payments/history?per_page=100')->assertOk()->json('data.items');

        $refs = collect($rows)->pluck('batch_reference')->all();
        $this->assertContains($myBatch->batch_reference, $refs);
        $this->assertNotContains($theirBatch->batch_reference, $refs);
    }

    public function test_business_a_cannot_show_business_b_batch(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'bs@test.local');
        $theirs = $this->supplier(self::B, 'Batch Show Theirs');

        $batch = SupplierPaymentBatch::create([
            'batch_reference' => 'BATCH-'.substr(md5(uniqid('', true)), 0, 12),
            'user_id' => $admin->id, 'payment_method' => 'cash',
            'total_amount' => 40, 'status' => 'completed', 'payment_date' => now()->toDateString(),
            'supplier_count' => 1,
        ]);
        SupplierPaymentBatchItem::create(['batch_id' => $batch->id, 'supplier_id' => $theirs->id, 'amount_paid' => 40, 'outstanding_before' => 40, 'remaining_after' => 0]);

        Sanctum::actingAs($admin);
        $this->getJson("/api/v1/supplier-bulk-payments/{$batch->id}")->assertStatus(403);
    }

    // ---- Purchase show / receive / return must refuse another business ----

    private function purchaseFor(string $type, User $admin): Purchase
    {
        $product = $this->product($type);
        $supplier = $this->supplier($type, 'Pur Sup '.$type);
        $purchase = Purchase::create([
            'supplier_id' => $supplier->id,
            'user_id' => $admin->id,
            'reference' => 'PUR-'.substr(md5(uniqid('', true)), 0, 12),
            'subtotal' => 100, 'tax' => 0, 'total' => 100,
            'paid_amount' => 100, 'credit_amount' => 0,
            'status' => 'received', 'purchase_date' => now()->toDateString(),
        ]);
        PurchaseItem::create([
            'purchase_id' => $purchase->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 2, 'received_quantity' => 2,
            'unit_cost' => 50, 'line_total' => 100,
        ]);

        return $purchase;
    }

    public function test_business_a_cannot_show_business_b_purchase(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'pu@test.local');
        $foreign = $this->purchaseFor(self::B, $admin);

        Sanctum::actingAs($admin);
        $this->getJson("/api/v1/purchases/{$foreign->id}")->assertStatus(403);
    }

    public function test_business_a_cannot_receive_business_b_purchase(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'pu2@test.local');
        $foreign = $this->purchaseFor(self::B, $admin);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/purchases/{$foreign->id}/receive", [
            'items' => [['id' => $foreign->items()->first()->id, 'quantity' => 1]],
        ])->assertStatus(403);
    }

    public function test_business_a_cannot_return_business_b_purchase(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'pu3@test.local');
        $foreign = $this->purchaseFor(self::B, $admin);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/purchases/{$foreign->id}/return")->assertStatus(403);
        // The foreign purchase must not have been reversed.
        $this->assertSame('received', $foreign->fresh()->status);
    }

    // ---- Same-business reads keep working ----

    public function test_business_a_can_show_own_purchase(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'pu4@test.local');
        $mine = $this->purchaseFor(self::A, $admin);

        Sanctum::actingAs($admin);
        $this->getJson("/api/v1/purchases/{$mine->id}")->assertOk();
    }
}
