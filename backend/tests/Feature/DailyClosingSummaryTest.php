<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\Expense;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Daily closing summary: aggregates today's real paid sales, expenses and
 * per-branch revenue into one admin notification, idempotent per day.
 */
class DailyClosingSummaryTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-close@example.com', 'phone' => '+10000009501',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function product(): Product
    {
        return Product::create([
            'category_id' => Category::create(['name' => 'Cat-'.substr(md5(uniqid('', true)), 0, 16), 'slug' => 'c-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'Item '.substr(md5(uniqid('', true)), 0, 6), 'sku' => 'IT-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 100, 'purchase_price' => 50, 'stock_quantity' => 100,
            'low_stock_threshold' => 1, 'is_active' => true, 'business_type' => 'retail',
        ]);
    }

    private function paidOrder(User $cashier, Product $product, string $method, float $total, ?int $branchId = null, ?string $businessType = null): PosOrder
    {
        $order = PosOrder::create([
            'order_number' => 'POS-'.substr(md5(uniqid('', true)), 0, 16),
            'user_id' => $cashier->id, 'branch_id' => $branchId,
            'business_type' => $businessType,
            'subtotal' => $total, 'tax' => 0, 'discount_amount' => 0, 'total' => $total,
            'paid_amount' => $total, 'credit_amount' => 0, 'payment_method' => $method,
            'currency' => 'PKR', 'status' => 'paid',
        ]);
        PosOrderItem::create([
            'pos_order_id' => $order->id, 'product_id' => $product->id,
            'product_name' => $product->name, 'unit_price' => $total, 'quantity' => 1, 'line_total' => $total,
        ]);

        return $order;
    }

    public function test_daily_closing_summary_aggregates_sales_expenses_and_branches(): void
    {
        Setting::set('business_type', 'retail');
        $admin = $this->admin();
        $product = $this->product();
        $branch = Branch::create(['name' => 'Main Branch', 'code' => 'MAIN', 'is_active' => true]);

        $this->paidOrder($admin, $product, 'cash', 300, $branch->id);
        $this->paidOrder($admin, $product, 'card', 200, $branch->id);
        Expense::create([
            'user_id' => $admin->id, 'category' => 'Rent', 'description' => 'Shop rent',
            'amount' => 100, 'expense_date' => now()->toDateString(), 'business_type' => 'retail',
        ]);

        $this->artisan('closing:daily')->assertExitCode(0);
        $this->artisan('closing:daily')->assertExitCode(0); // idempotent

        $n = UserNotification::where('user_id', $admin->id)->where('title', 'Daily closing summary')->get();
        $this->assertCount(1, $n);
        $data = $n->first()->data;
        $this->assertSame(2, (int) $data['orders_count']);
        $this->assertEquals(500.0, (float) $data['revenue']);
        $this->assertEquals(100.0, (float) $data['expenses']);
        $this->assertEquals(400.0, (float) $data['net']);
        $this->assertArrayHasKey('cash', $data['by_method']);
        $this->assertArrayHasKey('card', $data['by_method']);
        $this->assertSame('Main Branch', $data['by_branch'][0]['branch']);
        $this->assertEquals(500.0, (float) $data['by_branch'][0]['revenue']);
    }

    public function test_daily_closing_summary_is_business_scoped(): void
    {
        Setting::set('business_type', 'retail');
        $admin = $this->admin();
        $product = $this->product();
        $this->paidOrder($admin, $product, 'cash', 500, null, 'retail');

        // Switch to another vertical — the retail sale must not be counted.
        Setting::set('business_type', 'grocery');
        $this->artisan('closing:daily')->assertExitCode(0);

        $n = UserNotification::where('user_id', $admin->id)->where('title', 'Daily closing summary')->first();
        $this->assertNotNull($n);
        $this->assertEquals(0.0, (float) $n->data['revenue']);
    }
}
