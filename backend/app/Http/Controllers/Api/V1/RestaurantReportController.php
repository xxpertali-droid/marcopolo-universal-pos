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
     * Sales by category: units + revenue grouped by the product's category.
     */
    public function categorySales(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = PosOrderItem::query()
            ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->leftJoin('products', 'products.id', '=', 'pos_order_items.product_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->where('pos_order_items.is_cancelled', false)
            ->whereBetween('pos_orders.created_at', [$from, $to])
            ->whereHas('order', fn ($q) => $q->whereHas('items.product', fn ($p) => $p->where(\App\Models\Setting::activeBusinessScope())))
            ->select(
                DB::raw('COALESCE(categories.id, 0) as category_id'),
                DB::raw("COALESCE(categories.name, 'Uncategorized') as category_name"),
                DB::raw('SUM(pos_order_items.quantity) as units_sold'),
                DB::raw('SUM(pos_order_items.line_total) as revenue'),
                DB::raw('SUM(pos_order_items.food_cost) as food_cost'),
                DB::raw('SUM(pos_order_items.line_total - pos_order_items.food_cost) as gross_profit')
            )
            ->groupBy('categories.id', 'categories.name')
            ->orderByDesc('revenue')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Category sales retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'categories' => $rows,
                'totals' => [
                    'revenue' => round($rows->sum('revenue'), 2),
                    'food_cost' => round($rows->sum('food_cost'), 2),
                    'gross_profit' => round($rows->sum('gross_profit'), 2),
                ],
            ],
        ]);
    }

    /**
     * Kitchen preparation time: per station, how long tickets took to go from
     * printed → ready, plus ticket counts and average prep minutes.
     */
    public function kitchenPrepTime(Request $request)
    {
        [$from, $to] = $this->range($request);

        $tickets = \App\Models\KitchenTicket::with('station:id,name')
            ->whereBetween('created_at', [$from, $to])
            ->whereNotNull('ready_at')
            ->get();

        $byStation = $tickets->groupBy('kitchen_station_id')
            ->map(function ($group, $stationId) {
                $durations = $group->map(function ($t) {
                    $start = $t->started_at ?: $t->printed_at ?: $t->created_at;
                    return $start && $t->ready_at ? max(0, (float) $start->diffInMinutes($t->ready_at)) : null;
                })->filter(fn ($d) => $d !== null);

                return [
                    'station_id' => $stationId ?: null,
                    'station_name' => $group->first()->station?->name ?? 'Unassigned',
                    'tickets' => $group->count(),
                    'avg_prep_minutes' => $durations->count() ? round($durations->avg(), 1) : null,
                    'max_prep_minutes' => $durations->count() ? round($durations->max(), 1) : null,
                    'min_prep_minutes' => $durations->count() ? round($durations->min(), 1) : null,
                ];
            })
            ->values()
            ->sortByDesc('tickets')
            ->values();

        $allDurations = $tickets->map(function ($t) {
            $start = $t->started_at ?: $t->printed_at ?: $t->created_at;
            return $start && $t->ready_at ? max(0, (float) $start->diffInMinutes($t->ready_at)) : null;
        })->filter(fn ($d) => $d !== null);

        return response()->json([
            'success' => true,
            'message' => 'Kitchen prep time retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'stations' => $byStation,
                'totals' => [
                    'tickets_ready' => $tickets->count(),
                    'avg_prep_minutes' => $allDurations->count() ? round($allDurations->avg(), 1) : null,
                ],
            ],
        ]);
    }

    /**
     * Ingredient consumption: total quantity consumed per ingredient product
     * (from recipe deduction lines) over the period, with estimated cost.
     */
    public function ingredientConsumption(Request $request)
    {
        [$from, $to] = $this->range($request);

        // Consumption is recorded as stock adjustments with reason 'sale' whose
        // note references "Ingredients for <order>". We join the recipe
        // ingredients to derive per-ingredient quantities.
        $rows = \App\Models\StockAdjustment::query()
            ->join('products', 'products.id', '=', 'stock_adjustments.product_id')
            ->where('stock_adjustments.type', 'sale')
            ->where('stock_adjustments.quantity_change', '<', 0)
            ->whereBetween('stock_adjustments.created_at', [$from, $to])
            ->where(function ($q) {
                $q->where('products.business_type', \App\Models\Setting::activeBusinessType())
                  ->orWhereNull('products.business_type');
            })
            ->select(
                'products.id as product_id',
                'products.name as product_name',
                DB::raw('SUM(ABS(stock_adjustments.quantity_change)) as quantity_consumed'),
                DB::raw('SUM(ABS(stock_adjustments.quantity_change) * COALESCE(products.purchase_price, 0)) as estimated_cost')
            )
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('quantity_consumed')
            ->limit(200)
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Ingredient consumption retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'ingredients' => $rows,
                'totals' => [
                    'quantity' => round($rows->sum('quantity_consumed'), 3),
                    'estimated_cost' => round($rows->sum('estimated_cost'), 2),
                ],
            ],
        ]);
    }

    /**
     * Menu engineering: classify each menu item as Star / Plough-horse / Puzzle
     * / Dog using popularity (units sold) vs profitability (margin) quadrants.
     */
    public function menuEngineering(Request $request)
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
            ->orderByDesc('units_sold')
            ->get()
            ->map(function ($r) {
                $r->margin_percent = $r->revenue > 0 ? round(($r->gross_profit / $r->revenue) * 100, 1) : 0;
                return $r;
            });

        $avgUnits = $rows->count() ? $rows->avg('units_sold') : 0;
        $avgMargin = $rows->count() ? $rows->avg('margin_percent') : 0;

        $classified = $rows->map(function ($r) use ($avgUnits, $avgMargin) {
            $popular = $r->units_sold >= $avgUnits;
            $profitable = $r->margin_percent >= $avgMargin;
            $class = match (true) {
                $popular && $profitable => 'star',
                $popular && ! $profitable => 'plough_horse',
                ! $popular && $profitable => 'puzzle',
                default => 'dog',
            };
            $r->classification = $class;
            return $r;
        });

        return response()->json([
            'success' => true,
            'message' => 'Menu engineering retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'items' => $classified,
                'benchmarks' => ['avg_units' => round($avgUnits, 2), 'avg_margin_percent' => round($avgMargin, 1)],
                'summary' => [
                    'star' => $classified->where('classification', 'star')->count(),
                    'plough_horse' => $classified->where('classification', 'plough_horse')->count(),
                    'puzzle' => $classified->where('classification', 'puzzle')->count(),
                    'dog' => $classified->where('classification', 'dog')->count(),
                ],
            ],
        ]);
    }

    /**
     * Wastage: total quantity + value of food waste over the period, by reason.
     */
    public function wastage(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = \App\Models\Wastage::with('product:id,name')
            ->whereBetween('entry_date', [$from->toDateString(), $to->toDateString()])
            ->where(function ($q) {
                $q->where('business_type', \App\Models\Setting::activeBusinessType())
                  ->orWhereNull('business_type');
            })
            ->get();

        $byReason = $rows->groupBy('reason')
            ->map(fn ($g, $reason) => [
                'reason' => $reason,
                'quantity' => round($g->sum('quantity'), 3),
                'value' => round($g->sum('value'), 2),
            ])
            ->values()
            ->sortByDesc('value')
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Wastage report retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'entries' => $rows->map(fn ($w) => [
                    'id' => $w->id,
                    'product_name' => $w->product?->name,
                    'quantity' => $w->quantity,
                    'reason' => $w->reason,
                    'value' => $w->value,
                    'entry_date' => $w->entry_date?->toDateString(),
                ])->values(),
                'by_reason' => $byReason,
                'totals' => [
                    'quantity' => round($rows->sum('quantity'), 3),
                    'value' => round($rows->sum('value'), 2),
                ],
            ],
        ]);
    }

    /**
     * Daily closing: a single-day summary (defaults to today) — orders, sales,
     * food cost, tips, service charge, payment method breakdown.
     */
    public function dailyClosing(Request $request)
    {
        $date = $request->input('date') ? \Carbon\Carbon::parse($request->input('date'))->toDateString() : now()->toDateString();
        $from = \Carbon\Carbon::parse($date)->startOfDay();
        $to = \Carbon\Carbon::parse($date)->endOfDay();

        $orders = PosOrder::inActiveBusiness()
            ->whereBetween('created_at', [$from, $to])
            ->whereIn('status', ['paid', 'merged'])
            ->with('payments.paymentMethod')
            ->get();

        $byMethod = [];
        foreach ($orders as $o) {
            if ($o->payments->isNotEmpty()) {
                foreach ($o->payments as $p) {
                    $code = $p->paymentMethod?->code ?? 'unknown';
                    $byMethod[$code] = ($byMethod[$code] ?? 0) + (float) $p->amount - (float) $p->change_amount;
                }
            } else {
                $code = $o->payment_method ?: 'unknown';
                $byMethod[$code] = ($byMethod[$code] ?? 0) + (float) $o->paid_amount;
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Daily closing retrieved',
            'data' => [
                'date' => $date,
                'orders_count' => $orders->count(),
                'sales' => round($orders->sum('total'), 2),
                'food_cost' => round($orders->sum('food_cost'), 2),
                'gross_profit' => round($orders->sum('total') - $orders->sum('food_cost'), 2),
                'tips' => round($orders->sum('tip_amount'), 2),
                'service_charge' => round($orders->sum('service_charge'), 2),
                'discounts' => round($orders->sum('discount_amount'), 2),
                'by_method' => collect($byMethod)->map(fn ($v, $k) => ['method' => $k, 'amount' => round($v, 2)])->values(),
            ],
        ]);
    }

    /**
     * Branch performance: orders + sales per branch over the period.
     */
    public function branchPerformance(Request $request)
    {
        [$from, $to] = $this->range($request);

        $orders = PosOrder::inActiveBusiness()
            ->whereBetween('created_at', [$from, $to])
            ->whereIn('status', ['paid', 'merged'])
            ->with('branch:id,name')
            ->get();

        $rows = $orders->groupBy('branch_id')
            ->map(fn ($g, $branchId) => [
                'branch_id' => $branchId ?: null,
                'branch_name' => $g->first()->branch?->name ?? 'Unassigned',
                'orders_count' => $g->count(),
                'sales' => round($g->sum('total'), 2),
                'food_cost' => round($g->sum('food_cost'), 2),
                'gross_profit' => round($g->sum('total') - $g->sum('food_cost'), 2),
                'avg_order_value' => $g->count() ? round($g->sum('total') / $g->count(), 2) : 0,
            ])
            ->values()
            ->sortByDesc('sales')
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Branch performance retrieved',
            'data' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'branches' => $rows],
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
