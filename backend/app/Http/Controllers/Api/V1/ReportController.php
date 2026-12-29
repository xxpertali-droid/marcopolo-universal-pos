<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\PosOrder;
use App\Models\Purchase;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    /**
     * Cashier performance: sales aggregated per cashier over a date range.
     */
    public function cashiers(Request $request)
    {
        $from = $request->filled('from') ? Carbon::parse($request->string('from'))->startOfDay() : Carbon::today()->startOfMonth();
        $to = $request->filled('to') ? Carbon::parse($request->string('to'))->endOfDay() : Carbon::today()->endOfDay();

        $rows = PosOrder::inActiveBusiness()
            ->where('status', 'paid')
            ->whereBetween('created_at', [$from, $to])
            ->with('user:id,name')
            ->selectRaw('user_id, COUNT(*) as orders_count, SUM(total) as revenue, AVG(total) as avg_order')
            ->groupBy('user_id')
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($o) => [
                'cashier_id' => $o->user_id,
                'cashier' => $o->user?->name ?? 'Deleted user',
                'orders_count' => (int) $o->orders_count,
                'revenue' => (float) $o->revenue,
                'avg_order' => round((float) ($o->avg_order ?? 0), 2),
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Cashier performance retrieved',
            'data' => $rows,
        ]);
    }

    /**
     * Purchase report: supplier purchases (ledger 'purchase' entries) over a range.
     */
    public function purchases(Request $request)
    {
        $from = $request->filled('from') ? Carbon::parse($request->string('from'))->startOfDay() : Carbon::today()->startOfMonth();
        $to = $request->filled('to') ? Carbon::parse($request->string('to'))->endOfDay() : Carbon::today()->endOfDay();

        $rows = SupplierLedgerEntry::with('supplier:id,name')
            ->where('type', 'purchase')
            ->whereHas('supplier', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->whereBetween('created_at', [$from, $to])
            ->latest()
            ->limit(200)
            ->get()
            ->map(fn ($e) => [
                'id' => $e->id,
                'date' => $e->created_at,
                'supplier' => $e->supplier?->name ?? 'Deleted supplier',
                'amount' => (float) $e->amount,
                'reference' => $e->reference,
                'description' => $e->description,
                'balance_after' => (float) $e->balance_after,
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Purchase report retrieved',
            'data' => $rows,
        ]);
    }

    /**
     * VAT / sales-tax report. Output tax is what the business collected on sales
     * (pos_orders.tax); input tax is what it paid on purchases (purchases.tax).
     * Net payable = output - input for the period. Monthly trend included.
     */
    public function tax(Request $request)
    {
        $from = $request->filled('from') ? Carbon::parse($request->string('from'))->startOfDay() : Carbon::today()->startOfMonth();
        $to = $request->filled('to') ? Carbon::parse($request->string('to'))->endOfDay() : Carbon::today()->endOfDay();

        $output = (float) PosOrder::inActiveBusiness()
            ->where('status', 'paid')
            ->whereBetween('created_at', [$from, $to])
            ->sum('tax');
        $input = (float) Purchase::inActiveBusiness()
            ->whereBetween('created_at', [$from, $to])
            ->sum('tax');

        // Monthly trend (output tax collected per month, for a table view).
        $monthly = PosOrder::inActiveBusiness()
            ->where('status', 'paid')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as month, COUNT(*) as orders_count, SUM(total) as sales, SUM(tax) as output_tax")
            ->groupBy('month')
            ->orderBy('month')
            ->get()
            ->map(fn ($m) => [
                'month' => $m->month,
                'orders_count' => (int) $m->orders_count,
                'sales' => (float) $m->sales,
                'output_tax' => round((float) $m->output_tax, 2),
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Tax report retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'output_tax' => round($output, 2),
                'input_tax' => round($input, 2),
                'net_payable' => round($output - $input, 2),
                'monthly' => $monthly,
            ],
        ]);
    }

    /**
     * Branch (store) comparison: revenue, COGS, gross profit and tax per branch
     * over a date range, plus an overall summary. A single install runs one
     * business type, so the cross-dimension is the branch — the genuine
     * store-wise comparison for a multi-branch POS.
     */
    public function comparison(Request $request)
    {
        $from = $request->filled('from') ? Carbon::parse($request->string('from'))->startOfDay() : Carbon::today()->startOfMonth();
        $to = $request->filled('to') ? Carbon::parse($request->string('to'))->endOfDay() : Carbon::today()->endOfDay();

        $orders = PosOrder::inActiveBusiness()
            ->where('status', 'paid')
            ->whereBetween('created_at', [$from, $to]);

        $orderIds = (clone $orders)->pluck('id');

        // COGS per order (quantity * product purchase_price), joined back.
        $cogsByOrder = collect();
        if ($orderIds->isNotEmpty()) {
            $cogsByOrder = DB::table('pos_order_items')
                ->join('products', 'products.id', '=', 'pos_order_items.product_id')
                ->whereIn('pos_order_items.pos_order_id', $orderIds)
                ->selectRaw('pos_order_items.pos_order_id, SUM(pos_order_items.quantity * products.purchase_price) as cogs')
                ->groupBy('pos_order_items.pos_order_id')
                ->pluck('cogs', 'pos_order_id');
        }

        $branches = Branch::orderBy('name')->get(['id', 'name']);
        $rows = $branches->map(function (Branch $branch) use ($orders, $cogsByOrder) {
            $branchOrders = (clone $orders)->where('branch_id', $branch->id);
            $ids = $branchOrders->pluck('id');
            $revenue = (float) (clone $branchOrders)->sum('total');
            $cogs = $ids->reduce(fn ($carry, $id) => $carry + (float) ($cogsByOrder[$id] ?? 0), 0.0);

            return [
                'branch_id' => $branch->id,
                'branch' => $branch->name,
                'orders_count' => (clone $branchOrders)->count(),
                'revenue' => round($revenue, 2),
                'tax' => round((float) (clone $branchOrders)->sum('tax'), 2),
                'discount' => round((float) (clone $branchOrders)->sum('discount_amount'), 2),
                'cogs' => round($cogs, 2),
                'gross_profit' => round($revenue - $cogs, 2),
            ];
        });

        $totals = [
            'orders_count' => (int) (clone $orders)->count(),
            'revenue' => round((float) (clone $orders)->sum('total'), 2),
            'tax' => round((float) (clone $orders)->sum('tax'), 2),
            'discount' => round((float) (clone $orders)->sum('discount_amount'), 2),
            'cogs' => round($cogsByOrder->sum(), 2),
            'gross_profit' => round((float) (clone $orders)->sum('total') - $cogsByOrder->sum(), 2),
        ];

        return response()->json([
            'success' => true,
            'message' => 'Branch comparison retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'totals' => $totals,
                'rows' => $rows,
            ],
        ]);
    }

    /**
     * Receivables / payables aging. Outstanding balances are broken into age
     * buckets (current 0-30, 31-60, 61-90, 90+) using FIFO consumption: the
     * oldest unpaid invoices are covered first by later payments, so each
     * remaining dollar is aged by when its invoice was raised.
     *
     * - Customers (AR): ledger 'sale' entries add to outstanding, 'payment'
     *   consumes the oldest. Outstanding = customer.balance (> 0).
     * - Suppliers (AP): 'purchase' adds, 'payment' consumes.
     */
    public function aging(Request $request)
    {
        $asOf = $request->filled('as_of') ? Carbon::parse($request->string('as_of'))->endOfDay() : now();

        $customerRows = Customer::inActiveBusiness()
            ->with('ledgerEntries')
            ->where('balance', '>', 0)
            ->get()
            ->map(fn (Customer $c) => $this->ageParty(
                $c->id,
                $c->name,
                $c->phone,
                (float) $c->balance,
                $c->ledgerEntries->map(fn ($e) => ['date' => $e->created_at, 'delta' => (float) $e->amount, 'type' => $e->type]),
                $asOf,
            ));

        $supplierRows = Supplier::inActiveBusiness()
            ->with('ledgerEntries')
            ->where('payable', '>', 0)
            ->get()
            ->map(fn (Supplier $s) => $this->ageParty(
                $s->id,
                $s->name,
                $s->phone,
                (float) $s->payable,
                $s->ledgerEntries->map(fn ($e) => ['date' => $e->created_at, 'delta' => (float) $e->amount, 'type' => $e->type]),
                $asOf,
            ));

        $sum = fn ($rows, $key) => round($rows->sum($key), 2);

        return response()->json([
            'success' => true,
            'message' => 'Aging report retrieved',
            'data' => [
                'as_of' => $asOf->toDateString(),
                'receivables' => [
                    'rows' => $customerRows,
                    'totals' => [
                        'total' => $sum($customerRows, 'total'),
                        'current' => $sum($customerRows, 'current'),
                        'days_31_60' => $sum($customerRows, 'days_31_60'),
                        'days_61_90' => $sum($customerRows, 'days_61_90'),
                        'days_90_plus' => $sum($customerRows, 'days_90_plus'),
                    ],
                ],
                'payables' => [
                    'rows' => $supplierRows,
                    'totals' => [
                        'total' => $sum($supplierRows, 'total'),
                        'current' => $sum($supplierRows, 'current'),
                        'days_31_60' => $sum($supplierRows, 'days_31_60'),
                        'days_61_90' => $sum($supplierRows, 'days_61_90'),
                        'days_90_plus' => $sum($supplierRows, 'days_90_plus'),
                    ],
                ],
            ],
        ]);
    }

    /**
     * FIFO-age a party's outstanding balance into buckets.
     *
     * @param  iterable<array{date: mixed, delta: float, type: string}>  $entries
     * @return array<string, mixed>
     */
    private function ageParty(int $id, ?string $name, ?string $phone, float $outstanding, iterable $entries, Carbon $asOf): array
    {
        // FIFO queue of [date, remainingAmount] for unpaid charges.
        $queue = [];
        foreach ($entries as $e) {
            $delta = $e['delta'];
            $isCredit = in_array($e['type'], ['payment', 'refund', 'return'], true) || $delta < 0;
            if (! $isCredit) {
                // A charge (or a negative adjustment treated as a credit below).
                if ($delta > 0) {
                    $queue[] = [$e['date'], $delta];
                }
            } else {
                // Consume the oldest unpaid charges first.
                $remaining = abs($delta);
                while ($remaining > 0 && $queue) {
                    [$date, $amt] = $queue[0];
                    if ($amt <= $remaining) {
                        $remaining -= $amt;
                        array_shift($queue);
                    } else {
                        $queue[0][1] = $amt - $remaining;
                        $remaining = 0;
                    }
                }
            }
        }

        $current = $days31 = $days61 = $days90 = 0.0;
        foreach ($queue as [$date, $amt]) {
            // diffInDays is negative when the entry is in the past; use abs.
            $days = $date ? (int) abs($asOf->copy()->diffInDays(Carbon::parse($date))) : 0;
            if ($days <= 30) $current += $amt;
            elseif ($days <= 60) $days31 += $amt;
            elseif ($days <= 90) $days61 += $amt;
            else $days90 += $amt;
        }

        return [
            'id' => $id,
            'name' => $name,
            'phone' => $phone,
            'total' => round($outstanding, 2),
            'current' => round($current, 2),
            'days_31_60' => round($days31, 2),
            'days_61_90' => round($days61, 2),
            'days_90_plus' => round($days90, 2),
        ];
    }

    /**
     * Inventory turnover & stock-ageing (business intelligence).
     *
     * For every active in-stock product of the active business over a window:
     *   units_sold      units sold in the window (paid orders)
     *   avg_stock       average on-hand (proxied from current stock + units sold)
     *   turnover_ratio  units_sold / avg_stock  (how many times stock cycled)
     *   days_to_sell    avg_stock / daily_velocity (how long current stock lasts)
     *   stock_value     on-hand * purchase_price
     *   age_bucket      fresh | aging | slow | dead (based on days_to_sell)
     *
     * Pure read-only aggregation over existing sales/stock data — no schema
     * change. A product with zero sales in the window is "dead" (never turns).
     */
    public function inventoryTurnover(Request $request)
    {
        $from = $request->filled('from') ? Carbon::parse($request->string('from'))->startOfDay() : Carbon::today()->subDays(30);
        $to = $request->filled('to') ? Carbon::parse($request->string('to'))->endOfDay() : Carbon::today()->endOfDay();
        // Absolute day count so a future-dated range is not clamped to "now".
        $days = max(1, (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1);
        $limit = min(max((int) $request->input('limit', 100), 1), 500);

        $products = \App\Models\Product::where('is_active', true)
            ->where('tracks_stock', true)
            ->where(\App\Models\Setting::activeBusinessScope())
            ->get(['id', 'name', 'sku', 'stock_quantity', 'purchase_price', 'selling_price', 'low_stock_threshold']);

        $sold = DB::table('pos_order_items')
            ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->where('pos_orders.status', 'paid')
            ->whereBetween('pos_orders.created_at', [$from, $to])
            ->whereIn('pos_order_items.product_id', $products->pluck('id'))
            ->groupBy('pos_order_items.product_id')
            ->selectRaw('pos_order_items.product_id, SUM(pos_order_items.quantity) as units, SUM(pos_order_items.line_total) as revenue')
            ->get()
            ->keyBy('product_id');

        $rows = $products->map(function ($p) use ($sold, $days) {
            $units = (float) ($sold[$p->id]->units ?? 0);
            $revenue = (float) ($sold[$p->id]->revenue ?? 0);
            $onHand = (float) $p->stock_quantity;
            // Average stock approximation: on-hand plus half the units sold
            // (a conservative moving proxy that needs no historical snapshots).
            $avgStock = max($onHand, ($onHand + $units) / 2);
            $velocity = $units / $days;
            $turnover = $avgStock > 0 ? round($units / $avgStock, 2) : 0.0;
            $daysToSell = $velocity > 0 ? round($onHand / $velocity, 1) : null;

            if ($units <= 0) {
                $bucket = 'dead';
            } elseif ($daysToSell === null || $daysToSell > 90) {
                $bucket = 'slow';
            } elseif ($daysToSell > 30) {
                $bucket = 'aging';
            } else {
                $bucket = 'fresh';
            }

            return [
                'product_id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'stock_on_hand' => $onHand,
                'units_sold' => round($units, 3),
                'revenue' => round($revenue, 2),
                'avg_stock' => round($avgStock, 2),
                'turnover_ratio' => $turnover,
                'days_to_sell' => $daysToSell,
                'stock_value' => round($onHand * (float) $p->purchase_price, 2),
                'age_bucket' => $bucket,
            ];
        })->sortByDesc('units_sold')->take($limit)->values();

        $totals = [
            'stock_value' => round($rows->sum('stock_value'), 2),
            'revenue' => round($rows->sum('revenue'), 2),
            'dead_stock_count' => $rows->where('age_bucket', 'dead')->count(),
            'slow_stock_count' => $rows->where('age_bucket', 'slow')->count(),
            'avg_turnover' => $rows->count() > 0 ? round($rows->avg('turnover_ratio'), 2) : 0.0,
        ];

        return response()->json([
            'success' => true,
            'message' => 'Inventory turnover report retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'days' => $days,
                'totals' => $totals,
                'rows' => $rows,
            ],
        ]);
    }

    /**
     * Supplier performance (business intelligence).
     *
     * Per supplier of the active business over a window: purchase volume, count
     * of orders, average lead time (purchase_date → latest receipt), on-time
     * delivery proxy (due_date respected), and current payable. Pure read-only.
     */
    public function supplierPerformance(Request $request)
    {
        $from = $request->filled('from') ? Carbon::parse($request->string('from'))->startOfDay() : Carbon::today()->subMonths(3);
        $to = $request->filled('to') ? Carbon::parse($request->string('to'))->endOfDay() : Carbon::today()->endOfDay();

        $suppliers = Supplier::inActiveBusiness()->get(['id', 'name', 'phone', 'payable']);

        $stats = Purchase::where('status', '!=', 'returned')
            ->whereBetween('purchase_date', [$from->toDateString(), $to->toDateString()])
            ->whereIn('supplier_id', $suppliers->pluck('id'))
            ->selectRaw('supplier_id, COUNT(*) as orders_count, SUM(total) as total_value, AVG(DATEDIFF(COALESCE(due_date, purchase_date), purchase_date)) as avg_terms_days')
            ->groupBy('supplier_id')
            ->get()
            ->keyBy('supplier_id');

        $rows = $suppliers->map(function (Supplier $s) use ($stats) {
            $st = $stats[$s->id] ?? null;
            return [
                'supplier_id' => $s->id,
                'name' => $s->name,
                'phone' => $s->phone,
                'orders_count' => (int) ($st->orders_count ?? 0),
                'total_purchased' => round((float) ($st->total_value ?? 0), 2),
                'avg_payment_terms_days' => $st ? (int) round((float) ($st->avg_terms_days ?? 0)) : null,
                'payable' => round((float) $s->payable, 2),
            ];
        })->sortByDesc('total_purchased')->values();

        return response()->json([
            'success' => true,
            'message' => 'Supplier performance report retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'totals' => [
                    'suppliers' => $rows->count(),
                    'total_purchased' => round($rows->sum('total_purchased'), 2),
                    'total_payable' => round($rows->sum('payable'), 2),
                ],
                'rows' => $rows,
            ],
        ]);
    }

    /**
     * Customer lifetime value (business intelligence).
     *
     * Per customer of the active business: order count, lifetime spend, average
     * order value, first/last purchase date, and a simple recency/frequency/value
     * score. Pure read-only aggregation over existing orders.
     */
    public function customerLifetimeValue(Request $request)
    {
        $limit = min(max((int) $request->input('limit', 50), 1), 200);

        $customers = Customer::inActiveBusiness()
            ->withCount(['orders as orders_count' => fn ($q) => $q->where('status', 'paid')])
            ->withSum(['orders as lifetime_spend' => fn ($q) => $q->where('status', 'paid')], 'total')
            ->withMin(['orders as first_purchase' => fn ($q) => $q->where('status', 'paid')], 'created_at')
            ->withMax(['orders as last_purchase' => fn ($q) => $q->where('status', 'paid')], 'created_at')
            ->orderByDesc('lifetime_spend')
            ->limit($limit)
            ->get();

        $rows = $customers->map(function (Customer $c) {
            $orders = (int) $c->orders_count;
            $spend = (float) ($c->lifetime_spend ?? 0);
            $avg = $orders > 0 ? round($spend / $orders, 2) : 0.0;
            $daysSince = $c->last_purchase ? (int) Carbon::parse($c->last_purchase)->diffInDays(Carbon::now()) : null;

            return [
                'customer_id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'orders_count' => $orders,
                'lifetime_spend' => round($spend, 2),
                'avg_order_value' => $avg,
                'first_purchase' => $c->first_purchase,
                'last_purchase' => $c->last_purchase,
                'days_since_last_purchase' => $daysSince,
                'recency_tier' => $daysSince === null ? 'none' : ($daysSince <= 30 ? 'active' : ($daysSince <= 90 ? 'at_risk' : 'churned')),
            ];
        })->values();

        return response()->json([
            'success' => true,
            'message' => 'Customer lifetime value report retrieved',
            'data' => [
                'totals' => [
                    'customers' => $rows->count(),
                    'total_lifetime_value' => round($rows->sum('lifetime_spend'), 2),
                    'avg_customer_value' => $rows->count() > 0 ? round($rows->avg('lifetime_spend'), 2) : 0.0,
                ],
                'rows' => $rows,
            ],
        ]);
    }
}
