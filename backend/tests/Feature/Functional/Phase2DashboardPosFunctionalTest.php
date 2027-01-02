<?php

namespace Tests\Feature\Functional;

use App\Models\PosOrder;
use App\Models\Setting;
use Laravel\Sanctum\Sanctum;

/**
 * Phase 2 — Dashboard, POS checkout, receipts, printing (features 5, 6, 22, 23).
 */
class Phase2DashboardPosFunctionalTest extends FunctionalTestCase
{
    public function test_dashboard_empty_state_returns_zero_kpis(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $this->getJson('/api/v1/stats')
            ->assertStatus(200)
            ->assertJsonPath('data.revenue_today', 0)
            ->assertJsonPath('data.orders_today', 0)
            ->assertJsonPath('data.total_orders', 0)
            ->assertJsonPath('data.total_revenue', 0)
            ->assertJsonPath('data.customers_count', 0)
            ->assertJsonPath('data.suppliers_count', 0)
            ->assertJsonPath('data.top_products', [])
            ->assertJsonPath('data.low_stock', []);
    }

    public function test_dashboard_reflects_a_completed_sale(): void
    {
        Setting::set('tax_rate', '0');
        $this->asCashier();
        $product = $this->makeProduct(['selling_price' => 100, 'stock_quantity' => 10]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        Sanctum::actingAs($this->makeUser('admin'));

        $stats = $this->getJson('/api/v1/stats')->assertStatus(200);
        $stats->assertJsonPath('data.orders_today', 1)
            ->assertJsonPath('data.total_orders', 1)
            ->assertJsonPath('data.revenue_today', 200)
            ->assertJsonPath('data.total_revenue', 200);

        $top = $stats->json('data.top_products');
        $this->assertNotEmpty($top);
        $this->assertSame($product->id, $top[0]['id']);
        $this->assertSame(2, $top[0]['qty_sold']);
    }

    public function test_pos_checkout_persists_the_order_and_decrements_stock(): void
    {
        Setting::set('tax_rate', '0');
        $this->asCashier();
        $product = $this->makeProduct(['selling_price' => 100, 'stock_quantity' => 20]);

        $res = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
            'paid_amount' => 200,
        ])->assertStatus(201);

        $orderId = $res->json('data.id');
        $order = PosOrder::findOrFail($orderId);

        $this->assertSame('paid', $order->status);
        $this->assertNotEmpty($order->order_number);
        $this->assertEquals('200.00', $order->subtotal);
        $this->assertEquals('200.00', $order->total);
        $this->assertSame(18, (int) $product->fresh()->stock_quantity);
        $this->assertDatabaseHas('stock_adjustments', [
            'product_id' => $product->id,
            'type' => 'sale',
            'quantity_change' => -2,
        ]);

        // Persistence: the order is readable back through the API.
        $this->getJson("/api/v1/orders/{$orderId}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $orderId)
            ->assertJsonPath('data.order_number', $order->order_number)
            ->assertJsonPath('data.items.0.product_id', $product->id);
    }

    public function test_pos_checkout_rejects_an_empty_cart(): void
    {
        $this->asCashier();

        $this->postJson('/api/v1/orders', [
            'items' => [],
            'payment_method' => 'cash',
        ])->assertStatus(422)->assertJsonValidationErrors('items');
    }

    public function test_pos_checkout_rejects_an_unknown_product(): void
    {
        $this->asCashier();

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => 999999, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.product_id');
    }

    public function test_pos_checkout_rejects_zero_and_negative_quantities(): void
    {
        $this->asCashier();
        $product = $this->makeProduct(['stock_quantity' => 10]);

        foreach ([0, -3] as $qty) {
            $this->postJson('/api/v1/orders', [
                'items' => [['product_id' => $product->id, 'quantity' => $qty]],
                'payment_method' => 'cash',
            ])->assertStatus(422)->assertJsonValidationErrors('items.0.quantity');
        }
        $this->assertSame(10, (int) $product->fresh()->stock_quantity);
    }

    public function test_pos_checkout_rejects_selling_more_than_stock(): void
    {
        $this->asCashier();
        $product = $this->makeProduct(['stock_quantity' => 2]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
            'payment_method' => 'cash',
        ])->assertStatus(422);

        $this->assertSame(2, (int) $product->fresh()->stock_quantity);
        $this->assertDatabaseCount('pos_orders', 0);
    }

    public function test_pos_checkout_allows_selling_exactly_the_available_stock(): void
    {
        Setting::set('tax_rate', '0');
        $this->asCashier();
        $product = $this->makeProduct(['selling_price' => 50, 'stock_quantity' => 2]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $this->assertSame(0, (int) $product->fresh()->stock_quantity);
    }

    public function test_pos_checkout_rejects_an_invalid_payment_method(): void
    {
        $this->asCashier();
        $product = $this->makeProduct();

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'crypto-magic',
        ])->assertStatus(422)->assertJsonValidationErrors('payment_method');
    }

    public function test_receipt_payload_contains_everything_needed_to_print(): void
    {
        Setting::set('tax_rate', '0');
        $this->asCashier();
        $product = $this->makeProduct(['name' => 'Receipt Latte', 'selling_price' => 100, 'stock_quantity' => 10]);

        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
            'paid_amount' => 100,
        ])->assertStatus(201)->json('data.id');

        $data = $this->getJson("/api/v1/orders/{$orderId}")->assertStatus(200)->json('data');

        foreach (['order_number', 'items', 'subtotal', 'discount_amount', 'tax', 'total', 'payment_method', 'paid_amount', 'status', 'created_at'] as $key) {
            $this->assertArrayHasKey($key, $data, "Receipt payload missing [{$key}]");
        }
        $this->assertSame('Receipt Latte', $data['items'][0]['product_name'] ?? $data['items'][0]['name'] ?? null);
    }

    public function test_printer_settings_persist_and_reject_invalid_width(): void
    {
        Sanctum::actingAs($this->makeUser('admin'));

        $this->putJson('/api/v1/settings', [
            'print_receipt' => true,
            'receipt_width' => 80,
        ])->assertStatus(200);

        $this->getJson('/api/v1/settings')
            ->assertStatus(200)
            ->assertJsonPath('data.receipt_width', '80')
            ->assertJsonPath('data.print_receipt', true);

        $this->putJson('/api/v1/settings', ['receipt_width' => 99])
            ->assertStatus(422)
            ->assertJsonValidationErrors('receipt_width');
    }

    public function test_missing_order_returns_404(): void
    {
        $this->asCashier();

        $this->getJson('/api/v1/orders/999999')->assertStatus(404);
        $this->getJson('/api/v1/orders/999999/payments')->assertStatus(404);
    }

    public function test_cashier_can_sell_but_cannot_refund(): void
    {
        Setting::set('tax_rate', '0');
        $this->asCashier();
        $product = $this->makeProduct(['selling_price' => 100, 'stock_quantity' => 10]);

        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data.id');

        $this->postJson("/api/v1/orders/{$orderId}/refund")->assertStatus(403);
        $this->assertSame('paid', PosOrder::find($orderId)->status);
    }
}
