<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Category;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TaxComparisonReportTest extends TestCase
{
    use RefreshDatabase;

    private ?User $adminUser = null;

    private function admin(): User
    {
        return $this->adminUser ??= User::create([
            'name' => 'Admin', 'email' => 'admin-tax@example.com', 'phone' => '+10000001301',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function product(string $name, float $cost, float $price): Product
    {
        return Product::create([
            'category_id' => Category::create(['name' => $name.'-cat', 'slug' => strtolower($name).'-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => $name, 'sku' => strtoupper(substr($name, 0, 3)).'-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => $price, 'purchase_price' => $cost, 'stock_quantity' => 100,
            'low_stock_threshold' => 1, 'is_active' => true,
        ]);
    }

    private function paidOrder(User $cashier, Product $product, ?int $branchId = null): PosOrder
    {
        $order = PosOrder::create([
            'order_number' => 'POS-'.substr(md5(uniqid('', true)), 0, 16),
            'user_id' => $cashier->id,
            'branch_id' => $branchId,
            'subtotal' => 100, 'tax' => 8.75, 'discount_amount' => 0, 'total' => 108.75,
            'paid_amount' => 108.75, 'credit_amount' => 0, 'payment_method' => 'cash',
            'currency' => 'PKR', 'status' => 'paid',
        ]);
        PosOrderItem::create([
            'pos_order_id' => $order->id, 'product_id' => $product->id,
            'product_name' => $product->name, 'unit_price' => 100, 'quantity' => 1, 'line_total' => 100,
        ]);

        return $order;
    }

    public function test_tax_report_returns_output_input_and_net(): void
    {
        $cashier = $this->admin();
        $this->paidOrder($cashier, $this->product('TaxP', 40, 100));

        Supplier::create(['name' => 'Sup Tax', 'email' => 'sup-tax@example.com', 'phone' => '+10000001310']);
        $supplier = Supplier::first();
        Purchase::create([
            'supplier_id' => $supplier->id, 'user_id' => $cashier->id,
            'subtotal' => 1000, 'tax' => 87.5, 'total' => 1087.5, 'status' => 'received',
            'purchase_date' => now()->toDateString(),
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/v1/reports/tax')
            ->assertOk()
            ->assertJsonStructure(['data' => ['output_tax', 'input_tax', 'net_payable', 'monthly']])
            ->assertJsonPath('data.output_tax', 8.75)
            ->assertJsonPath('data.input_tax', 87.5)
            ->assertJsonPath('data.net_payable', -78.75);
    }

    public function test_tax_report_honors_date_range(): void
    {
        $cashier = $this->admin();
        $order = $this->paidOrder($cashier, $this->product('TaxRange', 40, 100));
        // Backdate the order via a direct query (Eloquent timestamps are guarded).
        \DB::table('pos_orders')->where('id', $order->id)->update(['created_at' => now()->subMonths(2)]);

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/v1/reports/tax?from='.now()->startOfMonth()->toDateString().'&to='.now()->endOfMonth()->toDateString())
            ->assertOk()
            ->assertJsonPath('data.output_tax', 0);
    }

    public function test_tax_report_is_admin_only(): void
    {
        $cashier = User::create([
            'name' => 'Cashier', 'email' => 'cashier-tax@example.com', 'phone' => '+10000001302',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/v1/reports/tax')
            ->assertStatus(403);
    }

    public function test_comparison_report_groups_by_branch(): void
    {
        $admin = $this->admin();
        $branchA = Branch::create(['name' => 'Karachi Main', 'code' => 'KHI']);
        $branchB = Branch::create(['name' => 'Lahore Branch', 'code' => 'LHE']);

        $product = $this->product('CompareP', 40, 100);
        $this->paidOrder($admin, $product, $branchA->id);
        $this->paidOrder($admin, $product, $branchA->id);
        $this->paidOrder($admin, $product, $branchB->id);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/reports/comparison')
            ->assertOk()
            ->assertJsonStructure(['data' => ['totals', 'rows']])
            ->assertJsonPath('data.totals.orders_count', 3)
            ->assertJsonPath('data.rows.0.branch', 'Karachi Main')
            ->assertJsonPath('data.rows.0.orders_count', 2)
            // Gross profit = revenue(incl. tax 108.75) - cogs(40) = 68.75 × 2 orders
            ->assertJsonPath('data.rows.0.gross_profit', 137.5)
            ->assertJsonPath('data.rows.1.branch', 'Lahore Branch')
            ->assertJsonPath('data.rows.1.orders_count', 1);
    }

    public function test_comparison_report_is_admin_only(): void
    {
        $cashier = User::create([
            'name' => 'Cashier', 'email' => 'cashier-cmp@example.com', 'phone' => '+10000001303',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);

        $this->actingAs($cashier, 'sanctum')
            ->getJson('/api/v1/reports/comparison')
            ->assertStatus(403);
    }
}
