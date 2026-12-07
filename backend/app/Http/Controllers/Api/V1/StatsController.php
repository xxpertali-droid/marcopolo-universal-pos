<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\PosOrder;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\Expense;
use App\Models\CustomerLedgerEntry;
use App\Models\SupplierLedgerEntry;
use Illuminate\Http\Request;
use Carbon\Carbon;

class StatsController extends Controller
{
    /**
     * Dashboard summary: revenue, orders, averages, weekly trend and low stock.
     */
    public function index()
    {
        $today = Carbon::today();
        $startOfWeek = Carbon::today()->subDays(6);

        $todayOrders = PosOrder::inActiveBusiness()->whereDate('created_at', $today)->where('status', 'paid');
        $revenueToday = (float) (clone $todayOrders)->sum('total');
        $ordersToday = (clone $todayOrders)->count();

        $todayOrderIds = (clone $todayOrders)->pluck('id');
        $itemsSoldToday = (int) \DB::table('pos_order_items')
            ->whereIn('pos_order_items.pos_order_id', $todayOrderIds)
            ->sum('pos_order_items.quantity');

        $totalRevenue = (float) PosOrder::inActiveBusiness()->where('status', 'paid')->sum('total');
        $totalOrders = PosOrder::inActiveBusiness()->where('status', 'paid')->count();

        // Last 7 days of revenue for the sales chart
        $weeklyRaw = PosOrder::inActiveBusiness()->where('status', 'paid')
            ->where('created_at', '>=', $startOfWeek)
            ->selectRaw('DATE(created_at) as day, SUM(total) as revenue')
            ->groupBy('day')
            ->pluck('revenue', 'day');

        $weekly = [];
        for ($i = 6; $i >= 0; $i--) {
            $date = Carbon::today()->subDays($i);
            $weekly[] = [
                'day' => $date->format('D'),
                'value' => (float) ($weeklyRaw[$date->toDateString()] ?? 0),
            ];
        }

        $lowStock = Product::with('category')
            ->where('is_active', true)
            // Strict business-type isolation: only the active business's low stock.
            // Untagged (legacy) products are treated as belonging (safe migration).
            ->where(Setting::activeBusinessScope())
            ->whereColumn('stock_quantity', '<=', 'low_stock_threshold')
            ->orderBy('stock_quantity')
            ->limit(10)
            ->get();

        $customersCount = Customer::count();
        $suppliersCount = Supplier::count();
        $receivables = (float) Customer::sum('balance');
        $payables = (float) Supplier::sum('payable');

        // Recent activity: latest orders + latest payments, merged by time.
        $recentOrders = PosOrder::inActiveBusiness()->with('customer:id,name')->latest()->limit(5)->get()
            ->map(fn ($o) => [
                'type' => 'order',
                'label' => $o->order_number,
                'party' => $o->customer?->name ?? 'Walk-in',
                'amount' => $o->total,
                'credit_amount' => $o->credit_amount,
                'created_at' => $o->created_at,
            ]);
        $recentPayments = CustomerLedgerEntry::with('customer:id,name')
            ->where('type', 'payment')->latest()->limit(4)->get()
            ->map(fn ($e) => [
                'type' => 'payment',
                'label' => $e->reference,
                'party' => $e->customer?->name ?? 'Customer',
                'amount' => $e->amount,
                'created_at' => $e->created_at,
            ]);
        $recentTransactions = $recentOrders
            ->concat($recentPayments)
            ->sortByDesc('created_at')
            ->values()
            ->take(8);

        return response()->json([
            'success' => true,
            'message' => 'Stats retrieved successfully',
            'data' => [
                'revenue_today' => $revenueToday,
                'orders_today' => $ordersToday,
                'items_sold_today' => $itemsSoldToday,
                'avg_order_value' => $ordersToday ? round($revenueToday / $ordersToday, 2) : 0,
                'total_revenue' => $totalRevenue,
                'total_orders' => $totalOrders,
                'weekly_sales' => $weekly,
                'low_stock' => $lowStock,
                'customers_count' => $customersCount,
                'suppliers_count' => $suppliersCount,
                'receivables' => $receivables,
                'payables' => $payables,
                'recent_transactions' => $recentTransactions,
            ],
        ]);
    }

    /**
     * Profit & Loss for a date range: revenue, COGS, gross profit, expenses, net.
     */
    public function profitLoss(Request $request)
    {
        $from = $request->filled('from') ? Carbon::parse($request->string('from'))->startOfDay() : Carbon::today()->startOfMonth();
        $to = $request->filled('to') ? Carbon::parse($request->string('to'))->endOfDay() : Carbon::today()->endOfDay();

        $orders = PosOrder::inActiveBusiness()->where('status', 'paid')->whereBetween('created_at', [$from, $to]);
        $revenue = (float) (clone $orders)->sum('total');
        $orderCount = (clone $orders)->count();

        $orderIds = (clone $orders)->pluck('id');
        $cogs = (float) \DB::table('pos_order_items')
            ->join('products', 'products.id', '=', 'pos_order_items.product_id')
            ->whereIn('pos_order_items.pos_order_id', $orderIds)
            ->selectRaw('SUM(pos_order_items.quantity * products.purchase_price) as cogs')
            ->value('cogs') ?? 0;

        $expenses = (float) Expense::whereBetween('expense_date', [$from, $to])->sum('amount');
        $gross = round($revenue - $cogs, 2);
        $net = round($gross - $expenses, 2);

        return response()->json([
            'success' => true,
            'message' => 'Profit & loss retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'revenue' => $revenue,
                'cogs' => round($cogs, 2),
                'gross_profit' => $gross,
                'expenses' => $expenses,
                'net_profit' => $net,
                'order_count' => $orderCount,
            ],
        ]);
    }
}
