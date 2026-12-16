<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SystemResetTest extends TestCase
{
    use RefreshDatabase;

    private function superOwner(): User
    {
        return User::create([
            'name' => 'Super Owner', 'email' => 'so-reset@example.com',
            'phone' => '+10000000003', 'password' => 'password',
            'role' => 'super_owner', 'status' => 'active',
        ]);
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'ad-reset@example.com',
            'phone' => '+10000000001', 'password' => 'password',
            'role' => 'admin', 'status' => 'active',
        ]);
    }

    /**
     * Seed one row of every representative domain so each scope's effect is
     * observable: a transaction (POS order, purchase, payment, inventory),
     * a catalog/contact (product, category, customer, supplier) and a
     * resource/config (branch, register, payment method).
     */
    private function seedDomain(): array
    {
        $branch = DB::table('branches')->insertGetId(['name' => 'Main Branch', 'code' => 'MB', 'is_active' => true]);
        $reg = DB::table('registers')->insertGetId(['name' => 'Counter 1', 'branch_id' => $branch, 'is_active' => true]);
        $pm = DB::table('payment_methods')->insertGetId(['name' => 'Cash', 'code' => 'CASH', 'is_active' => true]);
        $cat = DB::table('categories')->insertGetId(['name' => 'Grocery', 'slug' => 'grocery-reset', 'business_type' => 'grocery']);
        $prod = DB::table('products')->insertGetId([
            'category_id' => $cat, 'business_type' => 'grocery', 'name' => 'Atta',
            'sku' => 'RST-ATT-001', 'barcode' => '8964RST00001',
            'purchase_price' => 100, 'selling_price' => 150,
            'stock_quantity' => 50, 'low_stock_threshold' => 5, 'is_active' => true,
        ]);
        $cust = DB::table('customers')->insertGetId(['name' => 'Ali Customer']);
        $supp = DB::table('suppliers')->insertGetId(['name' => 'Bismillah Suppliers']);
        $user = $this->superOwner();
        $order = DB::table('pos_orders')->insertGetId([
            'order_number' => 'RST-1001', 'user_id' => $user->id,
            'subtotal' => 150, 'total' => 150, 'status' => 'paid',
        ]);
        DB::table('purchases')->insertGetId([
            'supplier_id' => $supp, 'purchase_date' => now()->toDateString(),
            'total' => 100, 'status' => 'received',
        ]);
        DB::table('payments')->insertGetId([
            'pos_order_id' => $order, 'payment_method_id' => $pm, 'amount' => 150,
        ]);
        DB::table('inventory')->insertGetId(['branch_id' => $branch, 'product_id' => $prod, 'quantity' => 50]);
        DB::table('settings')->insert(['key' => 'app_name', 'value' => 'Karachi Food POS']);

        return compact('branch', 'reg', 'pm', 'cat', 'prod', 'cust', 'supp', 'order', 'user');
    }

    public function test_preview_reports_all_scopes_and_counts(): void
    {
        $s = $this->seedDomain();

        $response = $this->actingAs($s['user'], 'sanctum')
            ->getJson('/api/v1/admin/system-reset/preview');

        $response->assertStatus(200)->assertJson(['success' => true]);
        $data = $response->json('data');
        $this->assertArrayHasKey('transactions', $data);
        $this->assertArrayHasKey('business', $data);
        $this->assertArrayHasKey('complete', $data);
        $this->assertGreaterThan(0, (int) $response->json('data.total'));
        // A POS order is a transaction record.
        $this->assertGreaterThan(0, (int) ($data['transactions']['pos_orders'] ?? 0));
    }

    public function test_reset_requires_reset_token(): void
    {
        $s = $this->seedDomain();

        $response = $this->actingAs($s['user'], 'sanctum')
            ->postJson('/api/v1/admin/system-reset', ['option' => 'transactions', 'confirm' => 'WRONG']);

        $response->assertStatus(422);
        // Nothing was deleted.
        $this->assertSame(1, (int) DB::table('pos_orders')->count());
    }

    public function test_reset_rejects_non_super_owner(): void
    {
        $s = $this->seedDomain();

        $response = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/admin/system-reset', ['option' => 'transactions', 'confirm' => 'RESET']);

        $response->assertStatus(403);
        $this->assertSame(1, (int) DB::table('pos_orders')->count());
    }

    public function test_transactions_scope_clears_records_but_preserves_catalog(): void
    {
        $s = $this->seedDomain();

        $response = $this->actingAs($s['user'], 'sanctum')
            ->postJson('/api/v1/admin/system-reset', ['option' => 'transactions', 'confirm' => 'RESET']);

        $response->assertStatus(200)->assertJson(['success' => true]);
        // Transactions cleared.
        $this->assertSame(0, (int) DB::table('pos_orders')->count());
        $this->assertSame(0, (int) DB::table('purchases')->count());
        $this->assertSame(0, (int) DB::table('payments')->count());
        $this->assertSame(0, (int) DB::table('inventory')->count());
        // Catalog + contacts + resources preserved.
        $this->assertSame(1, (int) DB::table('products')->count());
        $this->assertSame(1, (int) DB::table('categories')->count());
        $this->assertSame(1, (int) DB::table('customers')->count());
        $this->assertSame(1, (int) DB::table('suppliers')->count());
        $this->assertSame(1, (int) DB::table('branches')->count());
        $this->assertSame(1, (int) DB::table('registers')->count());
        $this->assertSame(1, (int) DB::table('users')->count());
        // Audit log records the reset.
        $this->assertSame(1, (int) DB::table('audit_logs')->count());
        $this->assertSame('system.reset', (string) DB::table('audit_logs')->value('action'));
    }

    public function test_business_scope_clears_catalog_and_transactions(): void
    {
        $s = $this->seedDomain();

        $this->actingAs($s['user'], 'sanctum')
            ->postJson('/api/v1/admin/system-reset', ['option' => 'business', 'confirm' => 'RESET'])
            ->assertStatus(200);

        $this->assertSame(0, (int) DB::table('pos_orders')->count());
        $this->assertSame(0, (int) DB::table('products')->count());
        $this->assertSame(0, (int) DB::table('categories')->count());
        $this->assertSame(0, (int) DB::table('customers')->count());
        $this->assertSame(0, (int) DB::table('suppliers')->count());
        // Super Owner + core settings survive; operational resources survive.
        $this->assertSame(1, (int) DB::table('users')->count());
        $this->assertSame('Karachi Food POS', (string) DB::table('settings')->where('key', 'app_name')->value('value'));
        $this->assertSame(1, (int) DB::table('branches')->count());
    }

    public function test_complete_scope_preserves_only_platform_infrastructure(): void
    {
        $s = $this->seedDomain();

        $this->actingAs($s['user'], 'sanctum')
            ->postJson('/api/v1/admin/system-reset', ['option' => 'complete', 'confirm' => 'RESET'])
            ->assertStatus(200);

        $this->assertSame(0, (int) DB::table('products')->count());
        $this->assertSame(0, (int) DB::table('customers')->count());
        $this->assertSame(0, (int) DB::table('branches')->count());
        $this->assertSame(0, (int) DB::table('registers')->count());
        $this->assertSame(0, (int) DB::table('payment_methods')->count());
        // Super Owner, settings and framework tables survive.
        $this->assertSame(1, (int) DB::table('users')->count());
        $this->assertSame(1, (int) DB::table('settings')->count());
        $this->assertGreaterThan(0, (int) DB::table('migrations')->count());
    }
}
