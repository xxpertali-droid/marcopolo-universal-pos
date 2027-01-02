<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CakeOrder;
use App\Models\CateringEvent;
use App\Models\Cheque;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use App\Models\Expense;
use App\Models\GarmentsExchange;
use App\Models\GiftVoucher;
use App\Models\HotelHousekeepingTask;
use App\Models\HotelReservation;
use App\Models\InstallmentPlan;
use App\Models\PosOrder;
use App\Models\Prescription;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductSerial;
use App\Models\ProductVariant;
use App\Models\RepairJob;
use App\Models\RestaurantReservation;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierLedgerEntry;
use App\Models\TailoringOrder;
use App\Models\Warranty;
use App\Support\BusinessType;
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

        // Range predicate (not whereDate) so the created_at index is usable.
        $todayOrders = PosOrder::inActiveBusiness()
            ->whereBetween('created_at', [$today->copy()->startOfDay(), $today->copy()->endOfDay()])
            ->where('status', 'paid');
        // One aggregate query instead of three (sum + count + a separate pass).
        $todayAgg = (clone $todayOrders)
            ->selectRaw('COALESCE(SUM(total),0) as revenue, COUNT(*) as cnt')
            ->first();
        $revenueToday = (float) $todayAgg->revenue;
        $ordersToday = (int) $todayAgg->cnt;

        // Today's paid order ids as a SUBQUERY (not a plucked IN-list): the
        // list can grow to thousands of bindings on a busy day, while the
        // subquery stays a single index lookup on pos_orders.
        $todayOrdersSub = (clone $todayOrders)->select('id');
        $itemsSoldToday = (int) \DB::table('pos_order_items')
            ->whereIn('pos_order_items.pos_order_id', $todayOrdersSub)
            ->sum('pos_order_items.quantity');

        // Total revenue + order count in a single query.
        $totals = PosOrder::inActiveBusiness()->where('status', 'paid')
            ->selectRaw('COALESCE(SUM(total),0) as revenue, COUNT(*) as cnt')
            ->first();
        $totalRevenue = (float) $totals->revenue;
        $totalOrders = (int) $totals->cnt;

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

        // Top products by quantity sold in the last 7 days, scoped to the active
        // business (the orders are already business-scoped via inActiveBusiness).
        // Columns are qualified with pos_orders.* because the join to
        // pos_order_items also carries a created_at timestamp (ambiguous
        // otherwise).
        $topIds = PosOrder::inActiveBusiness()
            ->where('pos_orders.status', 'paid')
            ->where('pos_orders.created_at', '>=', Carbon::today()->subDays(7))
            ->join('pos_order_items', 'pos_order_items.pos_order_id', '=', 'pos_orders.id')
            ->selectRaw('pos_order_items.product_id, SUM(pos_order_items.quantity) as qty_sold')
            ->groupBy('pos_order_items.product_id')
            ->orderByDesc('qty_sold')
            ->limit(5)
            ->get()
            ->keyBy('product_id');

        $topProducts = Product::with('category:id,name')
            ->whereIn('id', $topIds->keys())
            ->where(Setting::activeBusinessScope())
            ->get()
            ->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'selling_price' => (float) $p->selling_price,
                'image_url' => $p->image_url,
                'category' => $p->category ? ['id' => $p->category->id, 'name' => $p->category->name] : null,
                'qty_sold' => (int) ($topIds[$p->id]->qty_sold ?? 0),
            ])
            ->sortByDesc('qty_sold')
            ->values();

        // Today's expenses + profit (revenue − COGS − expenses) for the KPI cards.
        // Scoped to the active business type — expenses carry a business_type
        // (untagged legacy rows still count, see Setting::activeBusinessScope()).
        // expense_date is a DATE column: a plain equality lets the index work
        // (whereDate() wraps the column in DATE() and forces a scan).
        $expensesToday = (float) Expense::inActiveBusiness()->where('expense_date', $today->toDateString())->sum('amount');
        $cogsToday = (float) \DB::table('pos_order_items')
            ->join('products', 'products.id', '=', 'pos_order_items.product_id')
            ->whereIn('pos_order_items.pos_order_id', $todayOrdersSub)
            ->selectRaw('SUM(pos_order_items.quantity * products.purchase_price) as cogs')
            ->value('cogs') ?? 0;
        $profitToday = round($revenueToday - $cogsToday - $expensesToday, 2);

        // Customer / supplier KPIs: count + balance in one aggregate each, scoped
        // to the active business so one vertical's dashboard never totals another
        // vertical's customers or payables.
        $customerAgg = Customer::inActiveBusiness()
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(balance),0) as balance')->first();
        $supplierAgg = Supplier::inActiveBusiness()
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(payable),0) as payable')->first();
        $customersCount = (int) $customerAgg->cnt;
        $suppliersCount = (int) $supplierAgg->cnt;
        $receivables = (float) $customerAgg->balance;
        $payables = (float) $supplierAgg->payable;

        // Business-type-specific dashboard widgets. ISOLATED: only the ACTIVE
        // vertical's operational summary is computed; every other vertical gets
        // null so no foreign data leaks in. The restaurant payload is also
        // exposed under the historical `restaurant` key (backward-compatible).
        $activeType = Setting::activeBusinessType();
        $vertical = $this->verticalDashboard($activeType);
        $restaurant = $activeType === BusinessType::RESTAURANT ? $vertical : null;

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
            ->where('type', 'payment')
            ->whereHas('customer', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->latest()->limit(4)->get()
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
                'expenses_today' => $expensesToday,
                'profit_today' => $profitToday,
                'total_revenue' => $totalRevenue,
                'total_orders' => $totalOrders,
                'weekly_sales' => $weekly,
                'low_stock' => $lowStock,
                'top_products' => $topProducts,
                'customers_count' => $customersCount,
                'suppliers_count' => $suppliersCount,
                'receivables' => $receivables,
                'payables' => $payables,
                'recent_transactions' => $recentTransactions,
                'restaurant' => $restaurant,
                'vertical' => $vertical,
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

        // Subquery instead of plucking every order id into PHP (large ranges
        // used to transfer thousands of ids into an IN list).
        $cogs = (float) \DB::table('pos_order_items')
            ->join('products', 'products.id', '=', 'pos_order_items.product_id')
            ->whereIn('pos_order_items.pos_order_id', (clone $orders)->select('id'))
            ->selectRaw('SUM(pos_order_items.quantity * products.purchase_price) as cogs')
            ->value('cogs') ?? 0;

        $expenses = (float) Expense::inActiveBusiness()->whereBetween('expense_date', [$from, $to])->sum('amount');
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

    /**
     * Business-type-specific dashboard payload for the ACTIVE vertical.
     *
     * ISOLATED: returns data for the active business type only — a Grocery store
     * never sees hotel rooms, restaurant tables or prescriptions. Each vertical
     * returns exactly its own operational summary (real counts, never stubs);
     * the general type (and any type without vertical-specific widgets) returns
     * null so the generic dashboard renders unchanged. Every metric is a real
     * aggregate over the active business's records; tables carrying a
     * `business_type` column are scoped via activeBusinessScope(), and
     * product-linked tables without one (batches, serials, variants) are scoped
     * through their product. Tables that are inherently vertical (hotel rooms,
     * housekeeping, prescriptions) are isolated by the active-type gate itself.
     */
    private function verticalDashboard(string $type): ?array
    {
        $today = Carbon::today();
        $scope = Setting::activeBusinessScope();

        // Product-linked helpers (batches/serials/variants have no business_type
        // column, so they are scoped through their product).
        $batches = fn () => ProductBatch::whereHas('product', $scope);
        $serials = fn () => ProductSerial::whereHas('product', $scope);
        $variants = fn () => ProductVariant::whereHas('product', $scope);

        switch ($type) {
            case BusinessType::RESTAURANT:
                // One conditional-aggregate query instead of three per-status counts.
                $tableAgg = \DB::table('restaurant_tables')
                    ->selectRaw("SUM(CASE WHEN status IN ('occupied','reserved') THEN 1 ELSE 0 END) as open_tables, "
                        ."SUM(CASE WHEN status = 'available' THEN 1 ELSE 0 END) as tables_available, "
                        .'COUNT(*) as tables_total')
                    ->first();
                return [
                    'open_tables' => (int) $tableAgg->open_tables,
                    'tables_available' => (int) $tableAgg->tables_available,
                    'tables_total' => (int) $tableAgg->tables_total,
                    'kitchen_queue' => (int) \DB::table('kitchen_tickets')->whereIn('status', ['pending', 'preparing', 'ready'])->count(),
                    'pending_deliveries' => (int) \DB::table('deliveries')->where('status', '!=', 'delivered')->count(),
                    'reservations_today' => RestaurantReservation::where($scope)
                        ->whereBetween('reserved_at', [$today->copy()->startOfDay(), $today->copy()->endOfDay()])
                        ->whereIn('status', ['reserved', 'seated'])->count(),
                    'open_orders' => PosOrder::inActiveBusiness()
                        ->where('status', 'pending')->count(),
                ];

            case BusinessType::RETAIL:
                // One conditional-aggregate product query instead of two.
                $retailAgg = Product::where($scope)->where('is_active', true)
                    ->selectRaw('SUM(CASE WHEN discount_percent > 0 THEN 1 ELSE 0 END) as discounted, '
                        .'SUM(CASE WHEN stock_quantity <= low_stock_threshold THEN 1 ELSE 0 END) as low_stock')
                    ->first();
                return [
                    'returns_count' => PosOrder::inActiveBusiness()->where('status', 'refunded')->count(),
                    'discounted_products' => (int) $retailAgg->discounted,
                    'variants_count' => $variants()->count(),
                    'low_stock_count' => (int) $retailAgg->low_stock,
                ];

            case BusinessType::GROCERY:
                // One conditional-aggregate product query instead of four.
                $groceryAgg = Product::where($scope)->where('is_active', true)
                    ->selectRaw('SUM(CASE WHEN expiry_date IS NOT NULL AND expiry_date <= ? THEN 1 ELSE 0 END) as expiring_soon, '
                        .'SUM(CASE WHEN is_weighable = 1 THEN 1 ELSE 0 END) as weighable, '
                        .'SUM(CASE WHEN stock_quantity > 0 THEN 1 ELSE 0 END) as in_stock, '
                        .'SUM(CASE WHEN stock_quantity <= low_stock_threshold THEN 1 ELSE 0 END) as low_stock',
                        [$today->copy()->addDays(30)->toDateString()])
                    ->first();
                return [
                    'expiring_soon' => (int) $groceryAgg->expiring_soon,
                    'weighable_products' => (int) $groceryAgg->weighable,
                    'items_in_stock' => (int) $groceryAgg->in_stock,
                    'low_stock_count' => (int) $groceryAgg->low_stock,
                ];

            case BusinessType::BAKERY:
                return [
                    'active_cake_orders' => CakeOrder::where($scope)
                        ->whereNotIn('status', ['delivered', 'cancelled'])->count(),
                    'batches_in_stock' => $batches()->where('quantity', '>', 0)->count(),
                    'expiring_batches' => $batches()->whereNotNull('expiry_date')
                        ->where('expiry_date', '<=', $today->copy()->addDays(7))->count(),
                    'wastage_today' => (int) \DB::table('wastages')
                        ->where('entry_date', $today->toDateString())
                        ->where(function ($q) use ($scope) {
                            $q->where($scope)->orWhereNull('business_type');
                        })->count(),
                ];

            case BusinessType::MEDICAL:
                return [
                    'batches_expiring_soon' => $batches()->whereNotNull('expiry_date')
                        ->where('expiry_date', '<=', $today->copy()->addDays(30))->count(),
                    'prescriptions_today' => Prescription::where($scope)
                        ->whereBetween('created_at', [$today->copy()->startOfDay(), $today->copy()->endOfDay()])->count(),
                    'serials_in_stock' => $serials()->where('status', 'in_stock')->count(),
                    'low_stock_count' => Product::where($scope)->where('is_active', true)
                        ->whereColumn('stock_quantity', '<=', 'low_stock_threshold')->count(),
                ];

            case BusinessType::HOTEL:
                // One conditional-aggregate query instead of four per-status counts.
                $roomAgg = \DB::table('hotel_rooms')
                    ->selectRaw("SUM(CASE WHEN status = 'occupied' THEN 1 ELSE 0 END) as occupied, "
                        ."SUM(CASE WHEN status = 'available' THEN 1 ELSE 0 END) as available, "
                        ."SUM(CASE WHEN status = 'cleaning' THEN 1 ELSE 0 END) as cleaning, "
                        .'COUNT(*) as total')
                    ->first();
                return [
                    'rooms_occupied' => (int) $roomAgg->occupied,
                    'rooms_available' => (int) $roomAgg->available,
                    'rooms_cleaning' => (int) $roomAgg->cleaning,
                    'rooms_total' => (int) $roomAgg->total,
                    'checkins_today' => HotelReservation::where('check_in', $today->toDateString())
                        ->where('status', 'checked_in')->count(),
                    'checkouts_today' => HotelReservation::where('check_out', $today->toDateString())
                        ->where('status', 'checked_out')->count(),
                    'reservations_upcoming' => HotelReservation::where('status', 'reserved')
                        ->where('check_in', '>=', $today)->count(),
                    'housekeeping_pending' => HotelHousekeepingTask::whereIn('status', ['pending', 'in_progress'])->count(),
                ];

            case BusinessType::CATERING:
                $activeEvents = CateringEvent::where($scope)
                    ->whereIn('status', ['booked', 'confirmed', 'in_preparation']);
                return [
                    'upcoming_events' => (clone $activeEvents)->where('event_date', '>=', $today)->count(),
                    'open_quotations' => CateringEvent::where($scope)->where('status', 'quotation')->count(),
                    'advance_collected' => (float) (clone $activeEvents)->sum('advance_paid'),
                    'balance_remaining' => (float) (clone $activeEvents)
                        ->selectRaw('COALESCE(SUM(total - advance_paid), 0) as bal')->value('bal'),
                    'event_guests_total' => (int) (clone $activeEvents)->sum('guests'),
                ];

            case BusinessType::ELECTRONICS:
                return [
                    'warranties_active' => Warranty::where($scope)->where('status', 'active')->count(),
                    'repairs_open' => RepairJob::where($scope)
                        ->whereNotIn('status', ['delivered', 'cancelled'])->count(),
                    'serials_in_stock' => $serials()->where('status', 'in_stock')->count(),
                    'installments_active' => InstallmentPlan::where($scope)->where('status', 'active')->count(),
                ];

            case BusinessType::GARMENTS:
                return [
                    'tailoring_active' => TailoringOrder::where($scope)
                        ->whereNotIn('status', ['delivered', 'cancelled'])->count(),
                    'exchanges_open' => GarmentsExchange::where($scope)->where('status', 'approved')->count(),
                    'vouchers_active' => GiftVoucher::where($scope)->where('status', 'active')->count(),
                    'variants_count' => $variants()->count(),
                ];

            case BusinessType::WHOLESALE:
                return [
                    'receivables' => (float) Customer::inActiveBusiness()->sum('balance'),
                    'cheques_pending' => Cheque::where($scope)->where('status', 'pending')->count(),
                    'customer_groups' => (int) \App\Models\CustomerGroup::count(),
                    'min_order_products' => Product::where($scope)->where('is_active', true)
                        ->where('min_order_qty', '>', 0)->count(),
                ];

            default:
                // general (and any type without vertical-specific widgets).
                return null;
        }
    }
}
