<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RestaurantReportController extends Controller
{
    /**
     * Item-wise sales: units + revenue per menu item over the period.
     */
    public function itemSales(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = PosOrderItem::query()
            ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->where('pos_order_items.is_cancelled', false)
            ->whereBetween('pos_orders.created_at', [$from, $to])
            ->whereHas('order', fn ($q) => $q->whereHas('items.product', fn ($p) => $p->where(\App\Models\Setting::activeBusinessScope())))
            ->select(
                'pos_order_items.product_id',
                'pos_order_items.product_name',
                DB::raw('SUM(pos_order_items.quantity) as units_sold'),
                DB::raw('SUM(pos_order_items.line_total) as revenue'),
                DB::raw('SUM(pos_order_items.food_cost) as food_cost'),
                DB::raw('SUM(pos_order_items.line_total - pos_order_items.food_cost) as gross_profit')
            )
            ->groupBy('pos_order_items.product_id', 'pos_order_items.product_name')
            ->orderByDesc('revenue')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Item-wise sales retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'items' => $rows,
                'totals' => [
                    'revenue' => round($rows->sum('revenue'), 2),
                    'food_cost' => round($rows->sum('food_cost'), 2),
                    'gross_profit' => round($rows->sum('gross_profit'), 2),
                    'margin_percent' => $this->margin($rows->sum('revenue'), $rows->sum('food_cost')),
                ],
            ],
        ]);
    }

    /**
     * Food cost vs sales: daily sales, food cost and margin over the period.
     */
    public function foodCostVsSales(Request $request)
    {
        [$from, $to] = $this->range($request);

        $orders = PosOrder::inActiveBusiness()
            ->whereBetween('created_at', [$from, $to])
            ->whereIn('status', ['paid', 'merged'])
            ->get();

        $daily = $orders->groupBy(fn ($o) => $o->created_at->toDateString())
            ->map(fn ($group) => [
                'date' => $group->first()->created_at->toDateString(),
                'sales' => round($group->sum('total'), 2),
                'food_cost' => round($group->sum('food_cost'), 2),
                'gross_profit' => round($group->sum(fn ($o) => $o->total - $o->food_cost), 2),
                'orders_count' => $group->count(),
            ])
            ->values();

        $sales = round($orders->sum('total'), 2);
        $cost = round($orders->sum('food_cost'), 2);

        return response()->json([
            'success' => true,
            'message' => 'Food cost vs sales retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'daily' => $daily,
                'totals' => [
                    'sales' => $sales,
                    'food_cost' => $cost,
                    'gross_profit' => round($sales - $cost, 2),
                    'margin_percent' => $this->margin($sales, $cost),
                ],
            ],
        ]);
    }

    /**
     * Waiter performance: orders and revenue attributed to each waiter.
     */
    public function waiterPerformance(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = PosOrder::inActiveBusiness()
            ->whereBetween('created_at', [$from, $to])
            ->whereIn('status', ['paid', 'merged'])
            ->with('waiter:id,name')
            ->get()
            ->groupBy('waiter_id')
            ->map(fn ($group, $waiterId) => [
                'waiter_id' => $waiterId === '' ? null : (int) $waiterId,
                'waiter_name' => $group->first()->waiter?->name ?? 'Unassigned',
                'orders_count' => $group->count(),
                'sales' => round($group->sum('total'), 2),
                'avg_order_value' => $group->count() ? round($group->sum('total') / $group->count(), 2) : 0,
                'guests_served' => $group->sum('guests_count'),
            ])
            ->values()
            ->sortByDesc('sales')
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Waiter performance retrieved',
            'data' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'waiters' => $rows],
        ]);
    }

    /**
     * Table turnover: how many orders and how much revenue each table handled,
     * plus how long parties occupied it.
     */
    public function tableTurnover(Request $request)
    {
        [$from, $to] = $this->range($request);

        $orders = PosOrder::inActiveBusiness()
            ->whereNotNull('restaurant_table_id')
            ->whereBetween('created_at', [$from, $to])
            ->whereIn('status', ['paid', 'merged'])
            ->with('table:id,name,code,capacity')
            ->get();

        $rows = $orders->groupBy('restaurant_table_id')
            ->map(function ($group, $tableId) {
                $avgMinutes = null;
                $served = $group->filter(fn ($o) => $o->served_at);
                if ($served->isNotEmpty()) {
                    $total = $served->sum(fn ($o) => (float) $o->created_at->diffInMinutes($o->served_at));
                    $avgMinutes = round($total / $served->count(), 1);
                }

                return [
                    'table_id' => (int) $tableId,
                    'table_name' => $group->first()->table?->name ?? 'Unknown',
                    'capacity' => $group->first()->table?->capacity,
                    'turns' => $group->count(),
                    'revenue' => round($group->sum('total'), 2),
                    'avg_guests' => round($group->sum('guests_count') / max(1, $group->count()), 1),
                    'avg_occupancy_minutes' => $avgMinutes,
                ];
            })
            ->values()
            ->sortByDesc('turns')
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Table turnover retrieved',
            'data' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'tables' => $rows],
        ]);
    }

    private function range(Request $request): array
    {
        $from = $request->input('from') ? \Carbon\Carbon::parse($request->input('from'))->startOfDay() : now()->startOfMonth();
        $to = $request->input('to') ? \Carbon\Carbon::parse($request->input('to'))->endOfDay() : now()->endOfDay();

        return [$from, $to];
    }

    private function margin(float $revenue, float $cost): float
    {
        if ($revenue <= 0) {
            return 0.0;
        }

        return round(($revenue - $cost) / $revenue * 100, 1);
    }
}
