<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BakeryProductionCost;
use App\Models\CakeOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductionBatch;
use App\Models\ProductionConsumption;
use App\Models\ProductionOrder;
use App\Models\ProductionReservation;
use App\Models\Recipe;
use App\Models\Setting;
use App\Models\Wastage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BakeryReportController extends Controller
{
    /**
     * Daily production report: per-day produced quantity, cost and value.
     */
    public function dailyProduction(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = ProductionOrder::query()
            ->where('business_type', Setting::activeBusinessType())
            ->whereIn('status', ['completed', 'partially_completed'])
            ->whereBetween('completed_at', [$from, $to])
            ->select(
                DB::raw('DATE(completed_at) as day'),
                DB::raw('COUNT(*) as orders'),
                DB::raw('SUM(planned_qty) as planned_qty'),
                DB::raw('SUM(actual_yield) as produced_qty'),
                DB::raw('SUM(total_cost) as production_cost')
            )
            ->groupBy('day')
            ->orderBy('day')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Daily production retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'rows' => $rows->map(fn ($r) => [
                    'date' => $r->day,
                    'orders' => (int) $r->orders,
                    'planned_qty' => round((float) $r->planned_qty, 3),
                    'produced_qty' => round((float) $r->produced_qty, 3),
                    'production_cost' => round((float) $r->production_cost, 2),
                ])->values(),
            ],
        ]);
    }

    /**
     * Production cost report: cost breakdown per completed production order.
     */
    public function productionCost(Request $request)
    {
        [$from, $to] = $this->range($request);

        $orders = ProductionOrder::with('product:id,name', 'recipe:id,name')
            ->where('business_type', Setting::activeBusinessType())
            ->whereIn('status', ['completed', 'partially_completed'])
            ->whereBetween('completed_at', [$from, $to])
            ->orderByDesc('completed_at')
            ->limit(500)
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Production cost retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'rows' => $orders->map(fn ($o) => [
                    'production_order_id' => $o->id,
                    'order_number' => $o->order_number,
                    'product_name' => $o->product?->name,
                    'recipe_name' => $o->recipe?->name,
                    'produced_qty' => (float) $o->actual_yield,
                    'ingredient_cost' => (float) $o->ingredient_cost,
                    'labour_cost' => (float) $o->labour_cost,
                    'overhead_cost' => (float) $o->overhead_cost,
                    'packaging_cost' => (float) $o->packaging_cost,
                    'total_cost' => (float) $o->total_cost,
                    'cost_per_unit' => (float) $o->cost_per_unit,
                ])->values(),
                'totals' => [
                    'total_cost' => round($orders->sum('total_cost'), 2),
                    'ingredient_cost' => round($orders->sum('ingredient_cost'), 2),
                    'labour_cost' => round($orders->sum('labour_cost'), 2),
                    'overhead_cost' => round($orders->sum('overhead_cost'), 2),
                    'packaging_cost' => round($orders->sum('packaging_cost'), 2),
                ],
            ],
        ]);
    }

    /**
     * Ingredient consumption report: actual quantities consumed by ingredient.
     */
    public function ingredientConsumption(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = ProductionConsumption::query()
            ->join('production_orders', 'production_orders.id', '=', 'production_consumptions.production_order_id')
            ->join('products', 'products.id', '=', 'production_consumptions.ingredient_product_id')
            ->where('production_orders.business_type', Setting::activeBusinessType())
            ->whereBetween('production_orders.completed_at', [$from, $to])
            ->select(
                'products.id as product_id',
                'products.name',
                'products.purchase_price',
                DB::raw('SUM(production_consumptions.planned_qty) as planned_qty'),
                DB::raw('SUM(production_consumptions.actual_qty) as actual_qty'),
                DB::raw('SUM(production_consumptions.variance_qty) as variance_qty'),
                DB::raw('SUM(production_consumptions.total_cost) as total_cost')
            )
            ->groupBy('products.id', 'products.name', 'products.purchase_price')
            ->orderByDesc('total_cost')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Ingredient consumption retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'rows' => $rows->map(fn ($r) => [
                    'ingredient_product_id' => $r->product_id,
                    'ingredient_name' => $r->name,
                    'planned_qty' => round((float) $r->planned_qty, 3),
                    'actual_qty' => round((float) $r->actual_qty, 3),
                    'variance_qty' => round((float) $r->variance_qty, 3),
                    'total_cost' => round((float) $r->total_cost, 2),
                ])->values(),
            ],
        ]);
    }

    /**
     * Ingredient stock report: on-hand stock, reserved quantity and value.
     */
    public function ingredientStock()
    {
        $recipes = Recipe::with('ingredients.ingredient:id,name,sku,stock_quantity,purchase_price,unit_id')
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->get();

        $ids = $recipes->flatMap(fn ($r) => $r->ingredients->pluck('ingredient_product_id'))->unique()->values();
        $products = Product::with('unit:id,name,symbol')
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $reserved = ProductionReservation::query()
            ->where('status', 'reserved')
            ->select('ingredient_product_id', DB::raw('SUM(quantity) as qty'))
            ->groupBy('ingredient_product_id')
            ->pluck('qty', 'ingredient_product_id');

        $rows = $products->map(fn (Product $p) => [
            'ingredient_product_id' => $p->id,
            'name' => $p->name,
            'sku' => $p->sku,
            'unit' => $p->unit?->symbol ?: $p->unit?->name,
            'stock_quantity' => (float) $p->stock_quantity,
            'reserved_qty' => round((float) ($reserved[$p->id] ?? 0), 3),
            'available_qty' => round((float) $p->stock_quantity - (float) ($reserved[$p->id] ?? 0), 3),
            'purchase_price' => (float) $p->purchase_price,
            'stock_value' => round((float) $p->stock_quantity * (float) $p->purchase_price, 2),
        ])->values()->sortByDesc('stock_value')->values();

        return response()->json([
            'success' => true,
            'message' => 'Ingredient stock retrieved',
            'data' => [
                'rows' => $rows,
                'totals' => [
                    'stock_value' => round($rows->sum('stock_value'), 2),
                    'ingredients' => $rows->count(),
                ],
            ],
        ]);
    }

    /**
     * Batch performance report: per production batch, yield/variance/cost/profit.
     */
    public function batchPerformance(Request $request)
    {
        [$from, $to] = $this->range($request);

        $orders = ProductionOrder::with('product:id,name', 'recipe:id,name')
            ->where('business_type', Setting::activeBusinessType())
            ->whereIn('status', ['completed', 'partially_completed', 'failed'])
            ->whereBetween('completed_at', [$from, $to])
            ->orderByDesc('completed_at')
            ->limit(500)
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Batch performance retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'rows' => $orders->map(fn ($o) => [
                    'production_order_id' => $o->id,
                    'order_number' => $o->order_number,
                    'product_name' => $o->product?->name,
                    'recipe_name' => $o->recipe?->name,
                    'status' => $o->status,
                    'planned_qty' => (float) $o->planned_qty,
                    'actual_yield' => (float) $o->actual_yield,
                    'yield_percent' => (float) $o->yield_percent,
                    'waste_percent' => (float) $o->waste_percent,
                    'variance_percent' => (float) $o->variance_percent,
                    'total_cost' => (float) $o->total_cost,
                    'cost_per_unit' => (float) $o->cost_per_unit,
                    'gross_profit' => (float) $o->gross_profit,
                    'completed_at' => $o->completed_at,
                ])->values(),
            ],
        ]);
    }

    /**
     * Cake orders report: order counts, value and payments by status.
     */
    public function cakeOrders(Request $request)
    {
        [$from, $to] = $this->range($request);

        $orders = CakeOrder::query()
            ->whereBetween('delivery_date', [$from->toDateString(), $to->toDateString()])
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())
                  ->orWhereNull('business_type');
            })
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Cake orders report retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'summary' => [
                    'total_orders' => $orders->count(),
                    'total_value' => round($orders->sum('total_price'), 2),
                    'advance_collected' => round($orders->sum('advance_paid'), 2),
                    'balance_due' => round($orders->sum('balance_due'), 2),
                    'delivered' => $orders->where('status', 'delivered')->count(),
                    'pending' => $orders->whereIn('status', ['new', 'in_production', 'ready'])->count(),
                    'cancelled' => $orders->where('status', 'cancelled')->count(),
                ],
                'by_status' => $orders->groupBy('status')->map(fn ($g, $status) => [
                    'status' => $status,
                    'count' => $g->count(),
                    'value' => round($g->sum('total_price'), 2),
                ])->values(),
            ],
        ]);
    }

    /**
     * Expiry loss report: expired / near-expiry stock valued at cost, plus
     * recorded wastage of expired stock.
     */
    public function expiryLoss(Request $request)
    {
        [$from, $to] = $this->range($request);

        $expiredLots = ProductBatch::with('product:id,name,purchase_price')
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->where('quantity', '>', 0)
            ->whereNotNull('expiry_date')
            ->where('expiry_date', '<', now()->toDateString())
            ->get();

        $expiredWastage = Wastage::with('product:id,name')
            ->whereBetween('entry_date', [$from->toDateString(), $to->toDateString()])
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            })
            ->where(function ($q) {
                $q->where('spoilage_type', 'expired')->orWhere('reason', 'like', '%expir%');
            })
            ->get();

        $expiredLotsValue = $expiredLots->sum(fn ($b) => (float) $b->quantity * (float) ($b->cost_price ?? $b->product?->purchase_price ?? 0));

        return response()->json([
            'success' => true,
            'message' => 'Expiry loss retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'expired_lots' => $expiredLots->map(fn ($b) => [
                    'product_batch_id' => $b->id,
                    'product_name' => $b->product?->name,
                    'batch_number' => $b->batch_number,
                    'quantity' => (float) $b->quantity,
                    'expiry_date' => $b->expiry_date?->toDateString(),
                    'value' => round((float) $b->quantity * (float) ($b->cost_price ?? $b->product?->purchase_price ?? 0), 2),
                ])->values(),
                'expired_wastage' => $expiredWastage->map(fn ($w) => [
                    'product_name' => $w->product?->name,
                    'quantity' => (float) $w->quantity,
                    'value' => (float) $w->value,
                    'entry_date' => $w->entry_date?->toDateString(),
                    'reason' => $w->reason,
                ])->values(),
                'totals' => [
                    'expired_lot_value' => round($expiredLotsValue, 2),
                    'expired_wastage_value' => round($expiredWastage->sum('value'), 2),
                ],
            ],
        ]);
    }

    /**
     * Finished goods report: sellable stock by product, with batch/expiry info.
     */
    public function finishedGoods()
    {
        $products = Product::where(Setting::activeBusinessScope())
            ->where('is_active', true)
            ->where('is_semi_finished', false)
            ->where('is_packaging', false)
            ->with('unit:id,name,symbol')
            ->orderBy('name')
            ->get();

        $batches = ProductBatch::whereIn('product_id', $products->pluck('id'))
            ->where('quantity', '>', 0)
            ->get()
            ->groupBy('product_id');

        return response()->json([
            'success' => true,
            'message' => 'Finished goods retrieved',
            'data' => $products->map(function (Product $p) use ($batches) {
                $lots = $batches->get($p->id, collect());
                $soon = $lots->filter(fn ($b) => $b->expiry_date && $b->expiry_date->lte(now()->addDays(3)));
                $expired = $lots->filter(fn ($b) => $b->expiry_date && $b->expiry_date->lt(now()));

                return [
                    'product_id' => $p->id,
                    'name' => $p->name,
                    'sku' => $p->sku,
                    'stock_quantity' => (float) $p->stock_quantity,
                    'selling_price' => (float) $p->selling_price,
                    'shelf_life_days' => $p->shelf_life_days,
                    'expiry_date' => $p->expiry_date?->toDateString(),
                    'batches' => $lots->map(fn ($b) => [
                        'batch_number' => $b->batch_number,
                        'quantity' => (float) $b->quantity,
                        'expiry_date' => $b->expiry_date?->toDateString(),
                    ])->values(),
                    'near_expiry_qty' => round((float) $soon->sum('quantity'), 3),
                    'expired_qty' => round((float) $expired->sum('quantity'), 3),
                ];
            })->values(),
        ]);
    }

    /**
     * Bakery profitability report: revenue vs production cost vs gross profit,
     * with a per-product breakdown.
     */
    public function profitability(Request $request)
    {
        [$from, $to] = $this->range($request);

        $costs = BakeryProductionCost::query()
            ->join('production_orders', 'production_orders.id', '=', 'bakery_production_costs.production_order_id')
            ->where('production_orders.business_type', Setting::activeBusinessType())
            ->whereBetween('production_orders.completed_at', [$from, $to])
            ->select(
                DB::raw('SUM(bakery_production_costs.total_cost) as total_cost'),
                DB::raw('SUM(bakery_production_costs.ingredient_cost) as ingredient_cost'),
                DB::raw('SUM(bakery_production_costs.labour_cost) as labour_cost'),
                DB::raw('SUM(bakery_production_costs.overhead_cost) as overhead_cost'),
                DB::raw('SUM(bakery_production_costs.packaging_cost) as packaging_cost'),
                DB::raw('SUM(bakery_production_costs.revenue) as expected_revenue')
            )
            ->first();

        $revenue = (float) PosOrderItem::query()
            ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->where('pos_order_items.is_cancelled', false)
            ->whereIn('pos_orders.status', ['paid'])
            ->whereBetween('pos_orders.created_at', [$from, $to])
            ->whereHas('order', fn ($q) => $q->whereHas('items.product', fn ($p) => $p->where(Setting::activeBusinessScope())))
            ->sum('pos_order_items.line_total');

        $byProduct = ProductionOrder::query()
            ->join('products', 'products.id', '=', 'production_orders.product_id')
            ->where('production_orders.business_type', Setting::activeBusinessType())
            ->whereIn('production_orders.status', ['completed', 'partially_completed'])
            ->whereBetween('production_orders.completed_at', [$from, $to])
            ->select(
                'products.id as product_id',
                'products.name',
                DB::raw('SUM(production_orders.actual_yield) as qty_produced'),
                DB::raw('SUM(production_orders.total_cost) as production_cost'),
                DB::raw('SUM(production_orders.gross_profit) as gross_profit')
            )
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('production_cost')
            ->get();

        $totalCost = (float) $costs->total_cost;

        return response()->json([
            'success' => true,
            'message' => 'Bakery profitability retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'summary' => [
                    'revenue' => round($revenue, 2),
                    'production_cost' => round($totalCost, 2),
                    'ingredient_cost' => round((float) $costs->ingredient_cost, 2),
                    'labour_cost' => round((float) $costs->labour_cost, 2),
                    'overhead_cost' => round((float) $costs->overhead_cost, 2),
                    'packaging_cost' => round((float) $costs->packaging_cost, 2),
                    'gross_profit' => round($revenue - $totalCost, 2),
                    'margin_percent' => $revenue > 0 ? round(($revenue - $totalCost) / $revenue * 100, 2) : 0.0,
                    'expected_revenue' => round((float) $costs->expected_revenue, 2),
                ],
                'by_product' => $byProduct->map(fn ($r) => [
                    'product_id' => $r->product_id,
                    'product_name' => $r->name,
                    'qty_produced' => round((float) $r->qty_produced, 3),
                    'production_cost' => round((float) $r->production_cost, 2),
                    'gross_profit' => round((float) $r->gross_profit, 2),
                ])->values(),
            ],
        ]);
    }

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
        $labourRate = (float) (\App\Models\BakeryLabourRate::where('is_active', true)->orderByDesc('id')->value('hourly_rate') ?? 0);

        $recipes = Recipe::with('ingredients.ingredient:id,purchase_price', 'product:id,name,sku,selling_price')
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->get()
            ->map(function (Recipe $r) use ($labourRate) {
                $unitCost = $r->unitCost();
                $sell = (float) ($r->product?->selling_price ?? 0);
                $packaging = (float) ($r->packaging_cost ?? 0);
                $labour = round(((int) ($r->labour_minutes ?? 0)) / 60 * $labourRate, 2);
                $fullCost = round($unitCost + $packaging + $labour, 2);

                return [
                    'recipe_id' => $r->id,
                    'name' => $r->name,
                    'product_id' => $r->product_id,
                    'product_name' => $r->product?->name,
                    'yield_qty' => $r->yield_qty,
                    'ingredients_count' => $r->ingredients->count(),
                    'unit_cost' => $unitCost,
                    'ingredient_cost' => $unitCost,
                    'packaging_cost' => $packaging,
                    'labour_cost' => $labour,
                    'full_cost' => $fullCost,
                    'shelf_life_days' => $r->shelf_life_days,
                    'selling_price' => $sell,
                    'gross_margin' => round($sell - $unitCost, 2),
                    'margin_percent' => $sell > 0 ? round(($sell - $unitCost) / $sell * 100, 1) : 0,
                    'full_gross_margin' => round($sell - $fullCost, 2),
                    'full_margin_percent' => $sell > 0 ? round(($sell - $fullCost) / $sell * 100, 1) : 0,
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
