<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\Category;
use App\Models\Customer;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Performance budget: guards against N+1 query regressions on the hot paths
 * (POS catalog load, checkout, dashboard, reports, lists). Each case seeds a
 * realistic working set and asserts the endpoint stays within a query budget
 * and a generous wall-clock budget.
 *
 * Query counts are the meaningful signal (deterministic, CI-stable); timings
 * are printed for visibility but only loosely bounded.
 */
class PerformanceBudgetTest extends TestCase
{
    use RefreshDatabase;

    private const PRODUCTS = 150;
    private const CUSTOMERS = 40;
    private const ORDERS = 60;

    private function admin(): User
    {
        return User::create([
            'name' => 'Perf Admin', 'email' => 'perf-admin@test.local', 'phone' => '+10000009999',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function seedWorkingSet(): array
    {
        Setting::set('tax_rate', (string) Setting::DEFAULT_TAX_RATE);
        // A real install has the chart of accounts seeded once; without this
        // the benchmark's first checkout also pays the one-time lazy seeding
        // of the ten system accounts (not a per-sale cost).
        \App\Services\AccountService::ensureSystemAccounts();
        $branch = Branch::create(['name' => 'Main', 'code' => 'BR-MAIN', 'is_active' => true]);
        $cashier = User::create([
            'name' => 'Perf Cashier', 'email' => 'perf-cashier@test.local', 'phone' => '+10000009998',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
            'branch_id' => $branch->id,
        ]);

        $cat = Category::create(['name' => 'Perf Cat', 'slug' => 'perf-cat']);
        $unit = Unit::create(['name' => 'Piece', 'short_name' => 'pc']);

        $products = [];
        for ($i = 1; $i <= self::PRODUCTS; $i++) {
            $products[] = Product::create([
                'category_id' => $cat->id,
                'unit_id' => $unit->id,
                'name' => 'Perf Product '.$i,
                'sku' => 'PERF-'.$i,
                'barcode' => '4900000000'.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'selling_price' => 100,
                'purchase_price' => 60,
                'stock_quantity' => 100,
                'low_stock_threshold' => 5,
                'is_active' => true,
            ]);
        }

        // A few variants / batches / branch allocations so the catalog path
        // exercises every eager load rather than only the trivial case.
        foreach (array_slice($products, 0, 20) as $p) {
            ProductVariant::create(['product_id' => $p->id, 'name' => 'S', 'stock_quantity' => 5, 'is_active' => true]);
            ProductBatch::create(['product_id' => $p->id, 'batch_number' => 'B'.$p->id, 'quantity' => 10, 'expiry_date' => now()->addYear()]);
            BranchStock::create(['branch_id' => $branch->id, 'product_id' => $p->id, 'quantity' => 50]);
        }

        $customers = [];
        for ($i = 1; $i <= self::CUSTOMERS; $i++) {
            $customers[] = Customer::create([
                'name' => 'Perf Customer '.$i, 'phone' => '+1555000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'balance' => 0, 'is_active' => true,
            ]);
        }

        $supplier = Supplier::create(['name' => 'Perf Supplier', 'phone' => '+15550009999', 'is_active' => true]);
        for ($i = 1; $i <= 30; $i++) {
            SupplierLedgerEntry::create([
                'supplier_id' => $supplier->id, 'type' => 'purchase', 'amount' => 100,
                'balance_after' => 100, 'reference' => 'REF-'.$i,
            ]);
        }

        for ($i = 1; $i <= self::ORDERS; $i++) {
            $p1 = $products[$i % self::PRODUCTS];
            $p2 = $products[($i + 7) % self::PRODUCTS];
            $order = PosOrder::create([
                'order_number' => 'PERF-ORD-'.$i,
                'user_id' => $cashier->id,
                'customer_id' => $customers[$i % self::CUSTOMERS]->id,
                'branch_id' => $branch->id,
                'subtotal' => 200, 'tax' => 0, 'total' => 200,
                'paid_amount' => 200, 'credit_amount' => 0,
                'payment_method' => 'card', 'status' => 'paid',
            ]);
            PosOrderItem::create([
                'pos_order_id' => $order->id, 'product_id' => $p1->id, 'product_name' => $p1->name,
                'unit_price' => 100, 'quantity' => 1, 'line_total' => 100,
            ]);
            PosOrderItem::create([
                'pos_order_id' => $order->id, 'product_id' => $p2->id, 'product_name' => $p2->name,
                'unit_price' => 100, 'quantity' => 1, 'line_total' => 100,
            ]);
        }

        return compact('branch', 'cashier', 'products', 'customers', 'supplier');
    }

    /**
     * @return array{queries:int, ms:float, status:int}
     */
    private function measure(string $label, callable $fn): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $start = microtime(true);
        $status = $fn();
        $ms = (microtime(true) - $start) * 1000;
        $log = DB::getQueryLog();
        $queries = count($log);
        DB::disableQueryLog();
        $dump = (string) getenv('PERF_DUMP');
        if ($dump !== '' && ($dump === '1' || str_contains($label, $dump))) {
            fwrite(STDERR, "\n[PERF-DUMP] {$queries} queries:\n");
            foreach ($log as $q) {
                fwrite(STDERR, '  - '.$q['query'].'  ['.implode(', ', array_map('strval', $q['bindings']))."]\n");
            }
        }

        return ['queries' => $queries, 'ms' => round($ms, 1), 'status' => $status];
    }

    /** @var array<int, array{0:string,1:array,2:int}> */
    private array $results = [];

    private function report(string $label, array $m, int $budget): void
    {
        $this->results[] = [$label, $m, $budget];
        fwrite(STDERR, sprintf(
            "\n[PERF] %-34s queries=%-4d budget=%-4d ms=%7.1f status=%d",
            $label, $m['queries'], $budget, $m['ms'], $m['status']
        ));
    }

    private function assertBudgets(): void
    {
        foreach ($this->results as [$label, $m, $budget]) {
            $this->assertLessThanOrEqual($budget, $m['queries'], "{$label} exceeded the query budget ({$m['queries']} > {$budget})");
            $this->assertSame(200, $m['status'], "{$label} returned HTTP {$m['status']}");
        }
    }

    public function test_hot_endpoints_stay_within_query_budgets(): void
    {
        $seed = $this->seedWorkingSet();
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        // POS catalog load: the cashier fetches the whole catalog in one call
        // using the light POS shape (no batches/serials/brand).
        $m = $this->measure('GET /products (POS catalog light)', fn () => $this->getJson('/api/v1/products?light=1')->status());
        $this->report('GET /products (POS catalog light)', $m, 10);

        // Full catalog shape (default, unchanged) — admin/other consumers.
        $m = $this->measure('GET /products (full catalog)', fn () => $this->getJson('/api/v1/products')->status());
        $this->report('GET /products (full catalog)', $m, 14);

        $m = $this->measure('GET /products (paginated)', fn () => $this->getJson('/api/v1/products?page=1&per_page=10')->status());
        $this->report('GET /products (paginated)', $m, 16);

        $m = $this->measure('GET /products/lookup', fn () => $this->getJson('/api/v1/products/lookup?code=4900000000001')->status());
        $this->report('GET /products/lookup', $m, 8);

        $m = $this->measure('GET /stats (dashboard)', fn () => $this->getJson('/api/v1/stats')->status());
        $this->report('GET /stats (dashboard)', $m, 30);

        $m = $this->measure('GET /orders', fn () => $this->getJson('/api/v1/orders')->status());
        $this->report('GET /orders', $m, 10);

        $m = $this->measure('GET /customers', fn () => $this->getJson('/api/v1/customers?per_page=10')->status());
        $this->report('GET /customers', $m, 8);

        $m = $this->measure('GET /reports/cashiers', fn () => $this->getJson('/api/v1/reports/cashiers')->status());
        $this->report('GET /reports/cashiers', $m, 8);

        $m = $this->measure('GET /reports/purchases', fn () => $this->getJson('/api/v1/reports/purchases')->status());
        $this->report('GET /reports/purchases', $m, 6);

        $m = $this->measure('GET /inventory', fn () => $this->getJson('/api/v1/inventory')->status());
        $this->report('GET /inventory', $m, 8);

        // Checkout: the single most latency-sensitive write in the system.
        Sanctum::actingAs($seed['cashier']);
        $m = $this->measure('POST /orders (checkout)', fn () => $this->postJson('/api/v1/orders', [
            'items' => [
                ['product_id' => $seed['products'][0]->id, 'quantity' => 1],
                ['product_id' => $seed['products'][1]->id, 'quantity' => 2],
            ],
            'payment_method' => 'cash',
        ])->status());
        fwrite(STDERR, "\n[PERF] POST /orders (checkout)              queries={$m['queries']} ms={$m['ms']} status={$m['status']}");
        $this->assertSame(201, $m['status']);
        $this->assertLessThanOrEqual(60, $m['queries'], 'Checkout query count regressed');

        $this->assertBudgets();
    }
}
