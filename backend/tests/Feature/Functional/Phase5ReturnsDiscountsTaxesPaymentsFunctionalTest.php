<?php

namespace Tests\Feature\Functional;

use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\PosOrder;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\Supplier;
use Laravel\Sanctum\Sanctum;

/**
 * Phase 5 — Sales returns, purchase returns (see Phase 4), discounts, taxes,
 * payments, loyalty, udhaar/credit management (features 14–18, 26, 27).
 */
class Phase5ReturnsDiscountsTaxesPaymentsFunctionalTest extends FunctionalTestCase
{
    private function makeMethods(): array
    {
        return [
            'cash' => PaymentMethod::create(['name' => 'Cash', 'code' => 'cash', 'is_cash' => true, 'is_active' => true])->id,
            'card' => PaymentMethod::create(['name' => 'Card', 'code' => 'card', 'is_cash' => false, 'is_active' => true])->id,
        ];
    }

    public function test_refund_restores_stock_marks_refunded_and_blocks_double_refund(): void
    {
        Setting::set('tax_rate', '0');
        $product = $this->makeProduct(['selling_price' => 100, 'stock_quantity' => 10]);

        // Sale by a cashier.
        $cashier = $this->makeUser('cashier');
        Sanctum::actingAs($cashier);
        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data.id');
        $this->assertSame(8, (int) $product->fresh()->stock_quantity);

        // Refund by an admin restores stock and writes a ledger entry.
        $this->asAdmin();
        $this->postJson("/api/v1/orders/{$orderId}/refund", ['reason' => 'Customer changed mind'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'refunded');
        $this->assertSame(10, (int) $product->fresh()->stock_quantity);
        $this->assertSame('refunded', PosOrder::find($orderId)->status);
        $this->assertDatabaseHas('stock_adjustments', [
            'product_id' => $product->id,
            'type' => 'refund',
            'quantity_change' => 2,
        ]);

        // A second refund is rejected and does not double-restore stock.
        $this->postJson("/api/v1/orders/{$orderId}/refund")->assertStatus(422);
        $this->assertSame(10, (int) $product->fresh()->stock_quantity);

        // Persistence: the order reads back as refunded.
        $this->getJson("/api/v1/orders/{$orderId}")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'refunded');
    }

    public function test_refund_of_credit_sale_reverses_customer_udhaar(): void
    {
        Setting::set('tax_rate', '0');
        $this->asAdmin();
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['selling_price' => 100, 'stock_quantity' => 5]);

        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'credit',
            'customer_id' => $customer->id,
        ])->assertStatus(201)->json('data.id');
        $this->assertEquals('100.00', Customer::find($customer->id)->balance);

        $this->postJson("/api/v1/orders/{$orderId}/refund")->assertStatus(200);
        $this->assertEquals('0.00', Customer::find($customer->id)->balance);
        $this->assertSame(5, (int) $product->fresh()->stock_quantity);
    }

    public function test_refund_missing_order_returns_404(): void
    {
        $this->asAdmin();
        $this->postJson('/api/v1/orders/999999/refund')->assertStatus(404);
    }

    public function test_discount_boundaries(): void
    {
        Setting::set('tax_rate', '0');
        $this->asCashier();
        $product = $this->makeProduct(['selling_price' => 100, 'stock_quantity' => 10]);

        $base = [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ];

        // Negative discount is rejected.
        $this->postJson('/api/v1/orders', $base + ['discount' => -5])->assertStatus(422);
        // Discount above subtotal is rejected.
        $this->postJson('/api/v1/orders', $base + ['discount' => 101])->assertStatus(422);
        // Discount equal to subtotal (100% off) is allowed and totals zero.
        $r = $this->postJson('/api/v1/orders', $base + ['discount' => 100])->assertStatus(201);
        $this->assertSame('100.00', $r->json('data.subtotal'));
        $this->assertSame('100.00', $r->json('data.discount_amount'));
        $this->assertSame('0.00', $r->json('data.total'));

        // Normal partial discount persists.
        $r = $this->postJson('/api/v1/orders', $base + ['discount' => 15])->assertStatus(201);
        $this->assertSame('85.00', $r->json('data.total'));
        $this->assertDatabaseHas('pos_orders', ['id' => $r->json('data.id'), 'discount_amount' => 15, 'total' => 85]);
    }

    public function test_tax_is_applied_to_discounted_subtotal_and_can_be_disabled(): void
    {
        $this->asCashier();
        $product = $this->makeProduct(['selling_price' => 100, 'stock_quantity' => 10]);
        $base = [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ];

        // Default rate 8.75% on the discounted subtotal (100 - 20 = 80 -> 7.00).
        Setting::set('tax_rate', '8.75');
        $r = $this->postJson('/api/v1/orders', $base + ['discount' => 20])->assertStatus(201);
        $this->assertSame('7.00', $r->json('data.tax'));
        $this->assertSame('87.00', $r->json('data.total'));
        $this->assertDatabaseHas('pos_orders', ['id' => $r->json('data.id'), 'tax' => 7, 'total' => 87]);

        // Zero tax rate: no tax charged.
        Setting::set('tax_rate', '0');
        $r = $this->postJson('/api/v1/orders', $base)->assertStatus(201);
        $this->assertSame('0.00', $r->json('data.tax'));
        $this->assertSame('100.00', $r->json('data.total'));
    }

    public function test_split_payments_validation_and_persistence(): void
    {
        Setting::set('tax_rate', '0');
        $this->asAdmin();
        $m = $this->makeMethods();
        $product = $this->makeProduct(['selling_price' => 100, 'stock_quantity' => 5]);

        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
        ])->assertStatus(201)->json('data.id');

        // Lines that do not settle the total exactly are rejected.
        $this->postJson("/api/v1/orders/{$orderId}/payments", [
            'payments' => [['method_id' => $m['cash'], 'amount' => 50]],
        ])->assertStatus(422);

        // Unknown method and non-positive amounts are rejected.
        $this->postJson("/api/v1/orders/{$orderId}/payments", [
            'payments' => [['method_id' => 999999, 'amount' => 100]],
        ])->assertStatus(422)->assertJsonValidationErrors('payments.0.method_id');
        $this->postJson("/api/v1/orders/{$orderId}/payments", [
            'payments' => [
                ['method_id' => $m['cash'], 'amount' => -10],
                ['method_id' => $m['card'], 'amount' => 110],
            ],
        ])->assertStatus(422);
        $this->assertDatabaseCount('payments', 0);

        // Exact split succeeds and persists two tender lines.
        $this->postJson("/api/v1/orders/{$orderId}/payments", [
            'payments' => [
                ['method_id' => $m['cash'], 'amount' => 60],
                ['method_id' => $m['card'], 'amount' => 40],
            ],
        ])->assertStatus(201)->assertJsonCount(2, 'data');
        $this->assertDatabaseCount('payments', 2);

        $this->getJson("/api/v1/orders/{$orderId}/payments")
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/payments')
            ->assertStatus(200)
            ->assertJsonStructure(['success', 'data']);
    }

    public function test_loyalty_accrual_redemption_endpoint_and_bounds(): void
    {
        Setting::set('tax_rate', '0');
        $this->asCashier();
        $product = $this->makeProduct(['selling_price' => 100, 'stock_quantity' => 10]);
        $customer = $this->makeCustomer(['loyalty_points' => 300]);

        // Redeeming more points than the balance is rejected.
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
            'customer_id' => $customer->id,
            'redeem_points' => 301,
        ])->assertStatus(422);

        // Valid redemption: 40 points -> 40 discount, 60 charged, 60 earned.
        $r = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
            'customer_id' => $customer->id,
            'redeem_points' => 40,
        ])->assertStatus(201);
        $this->assertSame('40.00', $r->json('data.loyalty_discount'));
        $this->assertSame('60.00', $r->json('data.total'));

        $this->getJson("/api/v1/customers/{$customer->id}/loyalty")
            ->assertStatus(200)
            ->assertJsonPath('data.balance', 320)
            ->assertJsonPath('data.total_redeemed', 40);
        $this->assertDatabaseHas('customer_loyalty_ledger', [
            'customer_id' => $customer->id, 'type' => 'redeemed', 'points' => -40,
        ]);
        $this->assertDatabaseHas('customer_loyalty_ledger', [
            'customer_id' => $customer->id, 'type' => 'earned', 'points' => 60,
        ]);

        // Refunding the sale claws the earned points back and returns redeemed points.
        $orderId = $r->json('data.id');
        $this->asAdmin();
        $this->postJson("/api/v1/orders/{$orderId}/refund")->assertStatus(200);
        $this->assertSame(300, (int) Customer::find($customer->id)->loyalty_points);
    }

    public function test_udhaar_report_statement_and_payment_flow(): void
    {
        Setting::set('tax_rate', '0');
        $this->asAdmin();
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['selling_price' => 100, 'stock_quantity' => 10]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'credit',
            'customer_id' => $customer->id,
        ])->assertStatus(201);

        // Report lists the customer with the outstanding balance.
        $report = $this->getJson('/api/v1/reports/customer-udhaar')->assertStatus(200);
        $row = collect($report->json('data'))->firstWhere('id', $customer->id);
        $this->assertNotNull($row);
        $this->assertEquals(200, (float) $row['balance']);

        // Partial collection reduces the balance; statement shows both entries.
        $this->postJson("/api/v1/customers/{$customer->id}/payments", ['amount' => 150])
            ->assertStatus(201);
        $this->assertEquals('50.00', Customer::find($customer->id)->balance);

        $statement = $this->getJson("/api/v1/customers/{$customer->id}/statement")->assertStatus(200);
        $this->assertEquals(50, (float) $statement->json('data.outstanding'));
        $this->assertCount(2, $statement->json('data.entries'));

        // Settling the remainder removes the customer from the udhaar report.
        $this->postJson("/api/v1/customers/{$customer->id}/payments", ['amount' => 50])
            ->assertStatus(201);
        $report = $this->getJson('/api/v1/reports/customer-udhaar')->assertStatus(200);
        $this->assertNull(collect($report->json('data'))->firstWhere('id', $customer->id));
    }

    public function test_supplier_payables_report_reflects_purchase_and_payment(): void
    {
        $this->asAdmin();
        $supplier = $this->makeSupplier();
        $product = $this->makeProduct(['stock_quantity' => 5]);

        $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 3]],
            'paid_amount' => 0,
            'receive' => true,
        ])->assertStatus(201);
        $this->assertEquals('30.00', Supplier::find($supplier->id)->payable);

        $report = $this->getJson('/api/v1/reports/supplier-payables')->assertStatus(200);
        $row = collect($report->json('data'))->firstWhere('id', $supplier->id);
        $this->assertNotNull($row);
        $this->assertEquals(30, (float) $row['payable']);

        $this->postJson("/api/v1/suppliers/{$supplier->id}/payments", ['amount' => 30])
            ->assertStatus(201);
        $this->assertEquals('0.00', Supplier::find($supplier->id)->payable);

        $report = $this->getJson('/api/v1/reports/supplier-payables')->assertStatus(200);
        $this->assertNull(collect($report->json('data'))->firstWhere('id', $supplier->id));
    }

    public function test_returns_and_payment_permissions(): void
    {
        Setting::set('tax_rate', '0');
        // Cashier can read payments + udhaar report, but cannot refund or read payables.
        $this->asCashier();
        $product = $this->makeProduct(['selling_price' => 100, 'stock_quantity' => 5]);
        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data.id');

        $this->getJson('/api/v1/payments')->assertStatus(200);
        $this->getJson('/api/v1/reports/customer-udhaar')->assertStatus(200);
        $this->getJson('/api/v1/reports/supplier-payables')->assertStatus(403);
        $this->postJson("/api/v1/orders/{$orderId}/refund")->assertStatus(403);
        $this->assertDatabaseHas('pos_orders', ['id' => $orderId, 'status' => 'paid']);

        // Customer role is blocked from payment endpoints entirely.
        $this->asCustomer();
        $this->getJson('/api/v1/payments')->assertStatus(403);
        $this->getJson('/api/v1/reports/customer-udhaar')->assertStatus(403);
    }
}
