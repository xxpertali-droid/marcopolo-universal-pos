<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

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

    /**
     * Delivery & rider report: deliveries over the period, revenue from delivery
     * charges, rider fees, and a per-rider performance breakdown.
     */
    public function deliveryReport(Request $request)
    {
        [$from, $to] = $this->range($request);

        $deliveries = Delivery::with('rider:id,name,phone')
            ->whereBetween('created_at', [$from, $to])
            ->whereHas('posOrder', fn ($q) => $q->inActiveBusiness())
            ->get();

        $byRider = $deliveries->whereNotNull('rider_id')
            ->groupBy('rider_id')
            ->map(fn ($group, $riderId) => [
                'rider_id' => (int) $riderId,
                'rider_name' => $group->first()->rider?->name ?? 'Rider #'.$riderId,
                'deliveries_count' => $group->count(),
                'delivered_count' => $group->where('status', 'delivered')->count(),
                'delivery_charge' => round($group->sum('delivery_charge'), 2),
                'rider_fee' => round($group->sum('rider_fee'), 2),
                'avg_delivery_minutes' => $this->avgDeliveryMinutes($group),
            ])
            ->values()
            ->sortByDesc('deliveries_count')
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Delivery report retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'totals' => [
                    'deliveries' => $deliveries->count(),
                    'delivered' => $deliveries->where('status', 'delivered')->count(),
                    'cancelled' => $deliveries->where('status', 'cancelled')->count(),
                    'delivery_charge' => round($deliveries->sum('delivery_charge'), 2),
                    'rider_fee' => round($deliveries->sum('rider_fee'), 2),
                    'avg_delivery_minutes' => $this->avgDeliveryMinutes($deliveries),
                ],
                'by_rider' => $byRider,
                'status' => $deliveries->groupBy('status')
                    ->map(fn ($g, $s) => ['status' => $s, 'count' => $g->count()])
                    ->values(),
            ],
        ]);
    }

    /**
     * CSV export of any restaurant report. `type` selects the report; the same
     * from/to range is reused. Streams a CSV download (no PDF library — the
     * frontend prints/saves-to-PDF from the same rows).
     */
    public function export(Request $request)
    {
        [$from, $to] = $this->range($request);
        $type = $request->input('type', 'item-sales');

        [$headers, $rows] = match ($type) {
            'item-sales' => $this->itemSalesCsv($from, $to),
            'food-cost-vs-sales' => $this->foodCostCsv($from, $to),
            'waiter-performance' => $this->waiterCsv($from, $to),
            'table-turnover' => $this->turnoverCsv($from, $to),
            'delivery' => $this->deliveryCsv($from, $to),
            default => throw ValidationException::withMessages(['type' => 'Invalid report type.']),
        };

        $filename = 'restaurant-'.$type.'-'.$from->format('Ymd').'-'.$to->format('Ymd').'.csv';

        return new StreamedResponse(function () use ($headers, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel opens Urdu/RTL correctly
            fputcsv($out, $headers);
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function itemSalesCsv($from, $to): array
    {
        $r = json_decode($this->itemSales((new Request())->merge(['from' => $from->toDateString(), 'to' => $to->toDateString()]))->getContent(), true)['data'];

        return [
            ['Item', 'Units Sold', 'Revenue', 'Food Cost', 'Gross Profit'],
            collect($r['items'])->map(fn ($i) => [$i['product_name'], $i['units_sold'], $i['revenue'], $i['food_cost'], $i['gross_profit']])->all(),
        ];
    }

    private function foodCostCsv($from, $to): array
    {
        $r = json_decode($this->foodCostVsSales((new Request())->merge(['from' => $from->toDateString(), 'to' => $to->toDateString()]))->getContent(), true)['data'];

        return [
            ['Date', 'Sales', 'Food Cost', 'Gross Profit', 'Orders'],
            collect($r['daily'])->map(fn ($d) => [$d['date'], $d['sales'], $d['food_cost'], $d['gross_profit'], $d['orders_count']])->all(),
        ];
    }

    private function waiterCsv($from, $to): array
    {
        $r = json_decode($this->waiterPerformance((new Request())->merge(['from' => $from->toDateString(), 'to' => $to->toDateString()]))->getContent(), true)['data'];

        return [
            ['Waiter', 'Orders', 'Sales', 'Avg Order Value', 'Guests Served'],
            collect($r['waiters'])->map(fn ($w) => [$w['waiter_name'], $w['orders_count'], $w['sales'], $w['avg_order_value'], $w['guests_served']])->all(),
        ];
    }

    private function turnoverCsv($from, $to): array
    {
        $r = json_decode($this->tableTurnover((new Request())->merge(['from' => $from->toDateString(), 'to' => $to->toDateString()]))->getContent(), true)['data'];

        return [
            ['Table', 'Capacity', 'Turns', 'Revenue', 'Avg Guests', 'Avg Occupancy (min)'],
            collect($r['tables'])->map(fn ($t) => [$t['table_name'], $t['capacity'], $t['turns'], $t['revenue'], $t['avg_guests'], $t['avg_occupancy_minutes']])->all(),
        ];
    }

    private function deliveryCsv($from, $to): array
    {
        $r = json_decode($this->deliveryReport((new Request())->merge(['from' => $from->toDateString(), 'to' => $to->toDateString()]))->getContent(), true)['data'];

        return [
            ['Rider', 'Deliveries', 'Delivered', 'Delivery Charge', 'Rider Fee', 'Avg Minutes'],
            collect($r['by_rider'])->map(fn ($d) => [$d['rider_name'], $d['deliveries_count'], $d['delivered_count'], $d['delivery_charge'], $d['rider_fee'], $d['avg_delivery_minutes']])->all(),
        ];
    }

    private function avgDeliveryMinutes($group): ?float
    {
        $delivered = $group->filter(fn ($d) => $d->status === 'delivered' && $d->delivered_at);
        if ($delivered->isEmpty()) {
            return null;
        }

        return round($delivered->sum(fn ($d) => (float) $d->created_at->diffInMinutes($d->delivered_at)) / $delivered->count(), 1);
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
