<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\GarmentAlteration;
use App\Models\PosOrder;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\TailoringOrder;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Garments reporting: size / colour performance, collection and seasonal
 * sales, slow-moving variants, stock valuation, tailoring / alteration
 * revenue, product profitability and branch performance.
 */
class GarmentsReportController extends Controller
{
    use GuardsBusinessType;

    /** Size-wise sales + profit over a date range. */
    public function sizePerformance(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = $this->variantSalesQuery($from, $to)
            ->select(
                DB::raw('COALESCE(product_variants.size, "Unspecified") as size'),
                DB::raw('SUM(pos_order_items.quantity) as qty'),
                DB::raw('SUM(pos_order_items.line_total) as revenue'),
                DB::raw('SUM(pos_order_items.quantity * COALESCE(product_variants.purchase_price, products.purchase_price, 0)) as cost')
            )
            ->groupBy(DB::raw('COALESCE(product_variants.size, "Unspecified")'))
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($r) => $this->withProfit($r));

        return $this->report('Size performance', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'rows' => $rows]);
    }

    /** Colour-wise sales + profit over a date range. */
    public function colourPerformance(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = $this->variantSalesQuery($from, $to)
            ->select(
                DB::raw('COALESCE(product_variants.color, "Unspecified") as color'),
                DB::raw('SUM(pos_order_items.quantity) as qty'),
                DB::raw('SUM(pos_order_items.line_total) as revenue'),
                DB::raw('SUM(pos_order_items.quantity * COALESCE(product_variants.purchase_price, products.purchase_price, 0)) as cost')
            )
            ->groupBy(DB::raw('COALESCE(product_variants.color, "Unspecified")'))
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($r) => $this->withProfit($r));

        return $this->report('Colour performance', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'rows' => $rows]);
    }

    /** Collection-wise sales (product.collection_id → collection name). */
    public function collectionSales(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = DB::table('pos_order_items')
            ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->join('products', 'products.id', '=', 'pos_order_items.product_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'pos_order_items.variant_id')
            ->leftJoin('garment_collections', 'garment_collections.id', '=', 'products.collection_id')
            ->whereIn('pos_orders.status', ['paid'])
            ->whereBetween('pos_orders.created_at', [$from, $to])
            ->where(Setting::activeBusinessScope())
            ->select(
                DB::raw('COALESCE(garment_collections.name, products.season, "Unassigned") as collection'),
                DB::raw('SUM(pos_order_items.quantity) as qty'),
                DB::raw('SUM(pos_order_items.line_total) as revenue'),
                DB::raw('SUM(pos_order_items.quantity * COALESCE(product_variants.purchase_price, products.purchase_price, 0)) as cost')
            )
            ->groupBy(DB::raw('COALESCE(garment_collections.name, products.season, "Unassigned")'))
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($r) => $this->withProfit($r));

        return $this->report('Collection sales', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'rows' => $rows]);
    }

    /** Seasonal sales (product.season). */
    public function seasonalSales(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = DB::table('pos_order_items')
            ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->join('products', 'products.id', '=', 'pos_order_items.product_id')
            ->leftJoin('product_variants', 'product_variants.id', '=', 'pos_order_items.variant_id')
            ->whereIn('pos_orders.status', ['paid'])
            ->whereBetween('pos_orders.created_at', [$from, $to])
            ->where(Setting::activeBusinessScope())
            ->select(
                DB::raw('COALESCE(products.season, "Unassigned") as season'),
                DB::raw('SUM(pos_order_items.quantity) as qty'),
                DB::raw('SUM(pos_order_items.line_total) as revenue'),
                DB::raw('SUM(pos_order_items.quantity * COALESCE(product_variants.purchase_price, products.purchase_price, 0)) as cost')
            )
            ->groupBy(DB::raw('COALESCE(products.season, "Unassigned")'))
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($r) => $this->withProfit($r));

        return $this->report('Seasonal sales', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'rows' => $rows]);
    }

    /** Variants holding stock but with no sale in the window. */
    public function slowMovingVariants(Request $request)
    {
        $data = $request->validate(['days' => 'nullable|integer|min:7|max:365']);
        $days = (int) ($data['days'] ?? 60);
        $cutoff = now()->subDays($days);

        $soldVariantIds = DB::table('pos_order_items')
            ->whereNotNull('variant_id')
            ->where('created_at', '>', $cutoff)
            ->pluck('variant_id')
            ->all();

        $rows = ProductVariant::with('product:id,name,sku,purchase_price')
            ->where('is_active', true)
            ->where('stock_quantity', '>', 0)
            ->whereNotIn('id', $soldVariantIds)
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->orderByDesc('stock_quantity')
            ->limit(300)
            ->get()
            ->map(fn ($v) => [
                'variant_id' => $v->id,
                'product_id' => $v->product_id,
                'product' => $v->product?->name,
                'sku' => $v->sku,
                'size' => $v->size,
                'color' => $v->color,
                'stock_quantity' => (int) $v->stock_quantity,
                'stock_value' => round((float) $v->stock_quantity * (float) ($v->purchase_price ?? $v->product?->purchase_price ?? 0), 2),
            ]);

        return $this->report('Slow-moving variants', ['days' => $days, 'rows' => $rows]);
    }

    /** Stock valuation per product and variant (quantity × cost). */
    public function stockValuation()
    {
        $products = Product::where(Setting::activeBusinessScope())
            ->with('variants')
            ->get();

        $rows = [];
        $total = 0;
        foreach ($products as $p) {
            $variants = $p->variants;
            if ($variants->isNotEmpty()) {
                foreach ($variants as $v) {
                    $cost = (float) ($v->purchase_price ?? $p->purchase_price ?? 0);
                    $value = round((float) $v->stock_quantity * $cost, 2);
                    $total += $value;
                    $rows[] = [
                        'product_id' => $p->id, 'product' => $p->name,
                        'variant_id' => $v->id, 'variant' => $v->name,
                        'size' => $v->size, 'color' => $v->color,
                        'stock_quantity' => (int) $v->stock_quantity,
                        'unit_cost' => round($cost, 2),
                        'stock_value' => $value,
                    ];
                }
            } elseif ((float) $p->stock_quantity > 0) {
                $cost = (float) ($p->purchase_price ?? 0);
                $value = round((float) $p->stock_quantity * $cost, 2);
                $total += $value;
                $rows[] = [
                    'product_id' => $p->id, 'product' => $p->name,
                    'variant_id' => null, 'variant' => null,
                    'size' => null, 'color' => null,
                    'stock_quantity' => (float) $p->stock_quantity,
                    'unit_cost' => round($cost, 2),
                    'stock_value' => $value,
                ];
            }
        }

        usort($rows, fn ($a, $b) => $b['stock_value'] <=> $a['stock_value']);

        return $this->report('Stock valuation', ['total_value' => round($total, 2), 'rows' => $rows]);
    }

    /** Tailoring order report: status summary + order list. */
    public function tailoringOrders()
    {
        $orders = TailoringOrder::where(Setting::activeBusinessScope())->latest()->limit(300)->get();

        return $this->report('Tailoring orders', [
            'totals' => [
                'orders' => $orders->count(),
                'charges' => round($orders->sum('charges'), 2),
                'advance_paid' => round($orders->sum('advance_paid'), 2),
                'balance_due' => round($orders->sum('balance_due'), 2),
                'by_status' => $orders->groupBy('status')->map->count(),
            ],
            'rows' => $orders->map(fn ($o) => [
                'id' => $o->id, 'order_number' => $o->order_number,
                'customer_name' => $o->customer_name, 'status' => $o->status,
                'charges' => (float) $o->charges, 'advance_paid' => (float) $o->advance_paid,
                'balance_due' => (float) $o->balance_due,
                'delivery_date' => $o->delivery_date?->toDateString(),
            ])->values(),
        ]);
    }

    /** Alteration revenue report. */
    public function alterationRevenue(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = GarmentAlteration::where(Setting::activeBusinessScope())
            ->whereBetween('created_at', [$from, $to])
            ->get();

        return $this->report('Alteration revenue', [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'totals' => [
                'count' => $rows->count(),
                'revenue' => round($rows->where('status', '!=', 'cancelled')->sum('charges'), 2),
                'delivered' => $rows->where('status', 'delivered')->count(),
                'by_status' => $rows->groupBy('status')->map->count(),
            ],
            'rows' => $rows->map(fn ($a) => [
                'id' => $a->id, 'order_number' => $a->order_number,
                'customer_name' => $a->customer_name, 'alteration_type' => $a->alteration_type,
                'charges' => (float) $a->charges, 'status' => $a->status,
                'created_at' => $a->created_at,
            ])->values(),
        ]);
    }

    /** Product profitability: revenue − cost per product. */
    public function productProfitability(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = $this->variantSalesQuery($from, $to)
            ->select(
                'products.id as product_id',
                'products.name as product',
                DB::raw('SUM(pos_order_items.quantity) as qty'),
                DB::raw('SUM(pos_order_items.line_total) as revenue'),
                DB::raw('SUM(pos_order_items.quantity * COALESCE(product_variants.purchase_price, products.purchase_price, 0)) as cost')
            )
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('revenue')
            ->get()
            ->map(fn ($r) => $this->withProfit($r));

        return $this->report('Product profitability', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'rows' => $rows]);
    }

    /** Branch performance: sales, cost and profit per branch. */
    public function branchPerformance(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = DB::table('pos_orders')
            ->leftJoin('branches', 'branches.id', '=', 'pos_orders.branch_id')
            ->whereIn('pos_orders.status', ['paid'])
            ->whereBetween('pos_orders.created_at', [$from, $to])
            ->where(Setting::activeBusinessScope())
            ->select(
                DB::raw('COALESCE(branches.name, "Unassigned") as branch'),
                DB::raw('COUNT(pos_orders.id) as orders'),
                DB::raw('SUM(pos_orders.total) as revenue')
            )
            ->groupBy(DB::raw('COALESCE(branches.name, "Unassigned")'))
            ->orderByDesc('revenue')
            ->get();

        return $this->report('Branch performance', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'rows' => $rows]);
    }

    // ---- Helpers -------------------------------------------------------------

    private function variantSalesQuery(Carbon $from, Carbon $to)
    {
        return DB::table('pos_order_items')
            ->join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->join('products', 'products.id', '=', 'pos_order_items.product_id')
            ->join('product_variants', 'product_variants.id', '=', 'pos_order_items.variant_id')
            ->whereIn('pos_orders.status', ['paid'])
            ->whereBetween('pos_orders.created_at', [$from, $to])
            ->where(Setting::activeBusinessScope());
    }

    private function withProfit($row): array
    {
        $revenue = round((float) $row->revenue, 2);
        $cost = round((float) $row->cost, 2);
        $profit = round($revenue - $cost, 2);

        return array_merge((array) $row, [
            'qty' => round((float) $row->qty, 3),
            'revenue' => $revenue,
            'cost' => $cost,
            'profit' => $profit,
            'margin_percent' => $revenue > 0 ? round($profit / $revenue * 100, 1) : 0,
        ]);
    }

    private function report(string $message, array $data)
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => $data]);
    }

    private function range(Request $request): array
    {
        $from = $request->input('from') ? Carbon::parse($request->input('from'))->startOfDay() : now()->startOfMonth();
        $to = $request->input('to') ? Carbon::parse($request->input('to'))->endOfDay() : now()->endOfDay();

        return [$from, $to];
    }
}
