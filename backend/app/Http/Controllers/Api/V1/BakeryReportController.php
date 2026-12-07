<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CakeOrder;
use App\Models\PosOrderItem;
use App\Models\ProductionBatch;
use App\Models\Recipe;
use App\Models\Setting;
use App\Models\Wastage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BakeryReportController extends Controller
{
    /**
     * Production vs sales: how much of each recipe was produced vs sold, with
     * the revenue and food cost, over a date range.
     */
    public function productionVsSales(Request $request)
    {
        [$from, $to] = $this->range($request);

        $produced = ProductionBatch::query()
            ->join('recipes', 'recipes.id', '=', 'production_batches.recipe_id')
            ->join('products', 'products.id', '=', 'recipes.product_id')
            ->whereBetween('production_batches.created_at', [$from, $to])
            ->select(
                'recipes.product_id',
                'products.name',
                DB::raw('SUM(production_batches.qty_produced) as qty_produced'),
                DB::raw('SUM(production_batches.cost) as production_cost')
            )
            ->groupBy('recipes.product_id', 'products.name')
            ->get()
            ->keyBy('product_id');

        $sold = PosOrderItem::query()
            ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->where('pos_order_items.is_cancelled', false)
            ->whereIn('pos_orders.status', ['paid'])
            ->whereBetween('pos_orders.created_at', [$from, $to])
            ->whereHas('order', fn ($q) => $q->whereHas('items.product', fn ($p) => $p->where(Setting::activeBusinessScope())))
            ->select(
                'pos_order_items.product_id',
                DB::raw('SUM(pos_order_items.quantity) as qty_sold'),
                DB::raw('SUM(pos_order_items.line_total) as revenue')
            )
            ->groupBy('pos_order_items.product_id')
            ->get()
            ->keyBy('product_id');

        $rows = [];
        foreach ($produced as $productId => $p) {
            $s = $sold->get($productId);
            $rows[] = [
                'product_id' => $productId,
                'product_name' => $p->name,
                'qty_produced' => (float) $p->qty_produced,
                'qty_sold' => (float) ($s?->qty_sold ?? 0),
                'production_cost' => (float) $p->production_cost,
                'revenue' => (float) ($s?->revenue ?? 0),
                'gross_margin' => round((float) ($s?->revenue ?? 0) - (float) $p->production_cost, 2),
            ];
        }

        return response()->json([
            'success' => true,
            'message' => 'Production vs sales retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'rows' => collect($rows)->sortByDesc('qty_produced')->values(),
            ],
        ]);
    }

    /**
     * Wastage report: total value and breakdown by reason over a date range.
     */
    public function wastageReport(Request $request)
    {
        [$from, $to] = $this->range($request);

        $entries = Wastage::whereBetween('entry_date', [$from, $to])
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())
                  ->orWhereNull('business_type');
            })
            ->get();

        $byReason = $entries->groupBy('reason')
            ->map(fn ($g) => [
                'reason' => $g->first()->reason,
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
                'totals' => [
                    'quantity' => round($entries->sum('quantity'), 3),
                    'value' => round($entries->sum('value'), 2),
                ],
                'by_reason' => $byReason,
            ],
        ]);
    }

    /**
     * Order calendar: cake orders grouped by delivery date (with status), so
     * the calendar can render the production queue per day.
     */
    public function orderCalendar(Request $request)
    {
        [$from, $to] = $this->range($request);

        $orders = CakeOrder::with('customer:id,name')
            ->whereBetween('delivery_date', [$from, $to])
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())
                  ->orWhereNull('business_type');
            })
            ->orderBy('delivery_date')->orderBy('delivery_time')
            ->get();

        $byDate = $orders->groupBy(fn ($o) => $o->delivery_date->toDateString())
            ->map(fn ($g) => [
                'date' => $g->first()->delivery_date->toDateString(),
                'orders' => $g->map(fn ($o) => [
                    'id' => $o->id,
                    'order_number' => $o->order_number,
                    'customer_name' => $o->customer_name,
                    'flavour' => $o->flavour,
                    'weight_kg' => $o->weight_kg,
                    'fulfilment' => $o->fulfilment,
                    'delivery_time' => $o->delivery_time?->format('H:i'),
                    'status' => $o->status,
                    'balance_due' => $o->balance_due,
                ])->values(),
                'count' => $g->count(),
            ])
            ->values();

        $summary = [
            'total' => $orders->count(),
            'new' => $orders->where('status', 'new')->count(),
            'in_production' => $orders->where('status', 'in_production')->count(),
            'ready' => $orders->where('status', 'ready')->count(),
            'delivered' => $orders->where('status', 'delivered')->count(),
            'advance_collected' => round($orders->sum('advance_paid'), 2),
            'balance_due' => round($orders->sum('balance_due'), 2),
        ];

        return response()->json([
            'success' => true,
            'message' => 'Order calendar retrieved',
            'data' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $byDate, 'summary' => $summary],
        ]);
    }

    /**
     * Recipe cost report: per-unit cost, selling price and margin for every recipe.
     */
    public function recipeCost(Request $request)
    {
        $recipes = Recipe::with('ingredients.ingredient:id,purchase_price', 'product:id,name,sku,selling_price')
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->get()
            ->map(function (Recipe $r) {
                $unitCost = $r->unitCost();
                $sell = (float) ($r->product?->selling_price ?? 0);

                return [
                    'recipe_id' => $r->id,
                    'name' => $r->name,
                    'product_id' => $r->product_id,
                    'product_name' => $r->product?->name,
                    'yield_qty' => $r->yield_qty,
                    'ingredients_count' => $r->ingredients->count(),
                    'unit_cost' => $unitCost,
                    'selling_price' => $sell,
                    'gross_margin' => round($sell - $unitCost, 2),
                    'margin_percent' => $sell > 0 ? round(($sell - $unitCost) / $sell * 100, 1) : 0,
                ];
            })
            ->sortByDesc('margin_percent')
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Recipe cost report retrieved',
            'data' => ['recipes' => $recipes],
        ]);
    }

    private function range(Request $request): array
    {
        $from = $request->input('from') ? \Carbon\Carbon::parse($request->input('from'))->startOfDay() : now()->startOfMonth();
        $to = $request->input('to') ? \Carbon\Carbon::parse($request->input('to'))->endOfDay() : now()->endOfDay();

        return [$from, $to];
    }
}
