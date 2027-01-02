<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Salesman;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Wholesale finalisation: weighted-average costing, commission GL posting,
 * reminder delivery, portal password accounts, stock reservations,
 * quotation → sales order and shipment challans.
 */
class WholesaleFinalisationTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'wholesale');
    }

    private function next(): string
    {
        return (string) (++$this->seq);
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Wholesale Admin', 'email' => 'wsf-'.$this->next().'@local.test', 'phone' => '+1555'.$this->next(),
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function product(float $retail = 100, float $wholesale = 80, float $stock = 0): Product
    {
        $cat = \App\Models\Category::create([
            'name' => 'WSF-'.$this->next(), 'slug' => 'wsf-'.$this->next(), 'business_type' => 'wholesale',
        ]);

        return Product::create([
            'category_id' => $cat->id, 'business_type' => 'wholesale',
            'name' => 'Final-'.$this->next(), 'sku' => 'WSF-'.$this->next(),
            'selling_price' => $retail, 'wholesale_price' => $wholesale,
            'purchase_price' => $wholesale * 0.6, 'stock_quantity' => $stock, 'tracks_stock' => true,
        ]);
    }

    private function customer(array $attrs = []): Customer
    {
        return Customer::create(array_merge([
            'name' => 'Customer '.$this->next(),
            'phone' => '+1777'.$this->next(),
            'email' => 'cust-'.$this->next().'@local.test',
            'business_type' => 'wholesale',
            'price_level' => 'wholesale',
        ], $attrs));
    }

    private function supplier(): \App\Models\Supplier
    {
        return \App\Models\Supplier::create([
            'name' => 'Supplier '.$this->next(), 'phone' => '+1888'.$this->next(), 'business_type' => 'wholesale',
        ]);
    }

    // ---- Weighted-average costing -----------------------------------------

    public function test_weighted_average_cost_is_applied_on_purchase_receipts_and_used_by_reports(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $product = $this->product(100, 80, 0);
        $supplier = $this->supplier();

        $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 50]],
        ])->assertStatus(201);

        $this->assertEquals(50, round((float) $product->fresh()->avg_cost, 2));

        $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 70]],
        ])->assertStatus(201);

        // (10×50 + 10×70) / 20 = 60
        $this->assertEquals(60, round((float) $product->fresh()->avg_cost, 2));

        // Sell 5 units at 100 → revenue 500, COGS 5×60 = 300, profit 200.
        $customer = $this->customer(['price_level' => 'retail']);
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
            'payment_method' => 'cash', 'customer_id' => $customer->id,
        ])->assertStatus(201);

        $profit = $this->getJson('/api/v1/wholesale/reports/product-profitability')->assertOk()->json('data');
        $row = collect($profit['rows'])->firstWhere('product_id', $product->id);
        $this->assertEquals(500, round((float) $row['revenue'], 2));
        $this->assertEquals(300, round((float) $row['cost'], 2));
        $this->assertEquals(200, round((float) $row['gross_profit'], 2));
    }

    // ---- Commission GL posting --------------------------------------------

    public function test_commission_approval_and_payment_post_to_the_ledger_once(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $product = $this->product(100, 80, 50);
        $salesman = Salesman::create([
            'name' => 'Rep', 'phone' => '+1999'.$this->next(), 'commission_percent' => 10, 'business_type' => 'wholesale',
        ]);
        $customer = $this->customer(['salesman_id' => $salesman->id]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]], // 5 × 80 = 400
            'payment_method' => 'cash', 'customer_id' => $customer->id,
        ])->assertStatus(201);

        $commission = $this->getJson('/api/v1/wholesale/commissions')->assertOk()->json('data.rows.0');
        $this->assertEquals(40, round((float) $commission['commission_amount'], 2)); // 10% of 400

        $this->patchJson("/api/v1/wholesale/commissions/{$commission['id']}/status", ['status' => 'approved'])
            ->assertOk();
        $this->assertDatabaseHas('distributor_commissions', [
            'id' => $commission['id'], 'status' => 'approved',
        ]);
        $this->assertNotNull(\App\Models\DistributorCommission::find($commission['id'])->posted_at);

        $expense = \App\Models\Account::where('code', 'COMMISSION_EXPENSE')->first();
        $payable = \App\Models\Account::where('code', 'COMMISSION_PAYABLE')->first();
        $this->assertNotNull($expense);
        $this->assertNotNull($payable);
        $this->assertDatabaseHas('account_transactions', [
            'account_id' => $expense->id, 'type' => 'debit', 'amount' => '40.00',
        ]);
        $this->assertDatabaseHas('account_transactions', [
            'account_id' => $payable->id, 'type' => 'credit', 'amount' => '40.00',
        ]);

        $this->patchJson("/api/v1/wholesale/commissions/{$commission['id']}/status", ['status' => 'paid'])
            ->assertOk();
        $cash = \App\Models\Account::where('code', 'CASH')->first();
        $this->assertDatabaseHas('account_transactions', [
            'account_id' => $cash->id, 'type' => 'credit', 'amount' => '40.00',
        ]);

        // Backward transition is refused and posts nothing.
        $this->patchJson("/api/v1/wholesale/commissions/{$commission['id']}/status", ['status' => 'pending'])
            ->assertStatus(422);
    }

    // ---- Reminder delivery -------------------------------------------------

    public function test_payment_reminder_can_be_sent_by_email_and_in_app(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $customer = $this->customer(['credit_limit' => 1000]);
        $customer->charge(250, 'SALE-1', 'Opening balance', $admin->id, now()->subDays(45)->toDateString());

        $reminders = $this->postJson('/api/v1/wholesale/credit/reminders/generate')->assertStatus(201)->json('data');
        $this->assertNotEmpty($reminders);

        $sent = $this->postJson("/api/v1/wholesale/credit/reminders/{$reminders[0]['id']}/send")
            ->assertOk()->json('data');
        $this->assertSame('email', $sent['delivered_via']);
        $this->assertSame('sent', $sent['reminder']['status']);
        $this->assertNotNull($sent['reminder']['sent_at']);

        // Admin received an in-app notification as well.
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $admin->id, 'type' => 'payment',
        ]);
    }

    // ---- Portal password accounts -----------------------------------------

    public function test_portal_password_account_login_and_catalog(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $product = $this->product(100, 80, 50);
        $customer = $this->customer(['email' => 'portal-'.$this->next().'@local.test']);

        $set = $this->putJson("/api/v1/wholesale/customers/{$customer->id}/portal-password", [
            'password' => 'secret-pass-1',
        ])->assertOk()->json('data');
        $this->assertNotEmpty($set['portal_token']);

        // Wrong password is refused.
        auth()->forgetGuards();
        $this->postJson('/api/v1/wholesale/portal/login', [
            'identifier' => $customer->email, 'password' => 'wrong-password',
        ])->assertStatus(422);

        $login = $this->postJson('/api/v1/wholesale/portal/login', [
            'identifier' => $customer->email, 'password' => 'secret-pass-1',
        ])->assertOk()->json('data');
        $this->assertNotEmpty($login['portal_token']);

        $catalog = $this->getJson("/api/v1/wholesale/portal/{$login['portal_token']}/catalog")
            ->assertOk()->json('data');
        $this->assertEquals(80, $catalog['products'][0]['price']);
    }

    // ---- Stock reservation + quotation + challan ---------------------------

    public function test_shipment_reserves_stock_and_cancel_releases_it(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $warehouse = Branch::create(['name' => 'WH-'.$this->next(), 'code' => 'W'.$this->next(), 'is_warehouse' => true]);
        $product = $this->product(100, 80, 10);
        $product->addToBranchStock($warehouse->id, 10);
        $customer = $this->customer();

        $order = $this->postJson('/api/v1/wholesale/sales-orders', [
            'customer_id' => $customer->id, 'branch_id' => $warehouse->id,
            'items' => [['product_id' => $product->id, 'quantity' => 4]],
            'confirm' => true,
        ])->assertStatus(201)->json('data');

        $shipment = $this->postJson("/api/v1/wholesale/sales-orders/{$order['id']}/shipments", [])
            ->assertStatus(201)->json('data');

        $row = BranchStock::where('branch_id', $warehouse->id)->where('product_id', $product->id)->first();
        $this->assertEquals(4, (float) $row->reserved_quantity);
        $this->assertEquals(6, round((float) $product->fresh()->availableAt($warehouse->id), 3));

        // Cancel releases the reservation and leaves on-hand stock untouched.
        $this->postJson("/api/v1/wholesale/sales-orders/{$order['id']}/cancel")->assertOk();
        $row->refresh();
        $this->assertEquals(0, (float) $row->reserved_quantity);
        $this->assertEquals(10, (float) $row->quantity);

        // A fresh order + shipment can still raise a delivery challan.
        $order2 = $this->postJson('/api/v1/wholesale/sales-orders', [
            'customer_id' => $customer->id, 'branch_id' => $warehouse->id,
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'confirm' => true,
        ])->assertStatus(201)->json('data');
        $shipment2 = $this->postJson("/api/v1/wholesale/sales-orders/{$order2['id']}/shipments", [])
            ->assertStatus(201)->json('data');

        $challan = $this->postJson("/api/v1/wholesale/shipments/{$shipment2['id']}/challan", [
            'bilty_number' => 'BILTY-001', 'transport_name' => 'TCS',
        ])->assertStatus(201)->json('data');
        $this->assertSame('BILTY-001', $challan['bilty_number']);
        $this->assertEquals(2, (float) $challan['total_qty']);
    }

    public function test_quotation_converts_to_a_confirmed_sales_order(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $product = $this->product(100, 80, 50);
        $customer = $this->customer();

        $quotation = $this->postJson('/api/v1/quotations', [
            'customer_id' => $customer->id,
            'items' => [['product_id' => $product->id, 'quantity' => 3, 'unit_price' => 75]],
        ])->assertStatus(201)->json('data');
        $quotationId = $quotation['id'];

        $order = $this->postJson("/api/v1/wholesale/quotations/{$quotationId}/to-sales-order")
            ->assertStatus(201)->json('data');

        $this->assertSame('confirmed', $order['status']);
        $this->assertEquals(225, round((float) $order['subtotal'], 2)); // 3 × 75
        $this->assertSame('converted', \App\Models\Quotation::find($quotationId)->status);

        // Re-converting is refused.
        $this->postJson("/api/v1/wholesale/quotations/{$quotationId}/to-sales-order")->assertStatus(422);
    }
}
