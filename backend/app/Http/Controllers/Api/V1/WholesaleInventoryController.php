<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Wholesale inventory: multi-warehouse overview, batch tracking, expiry
 * management and purchase forecasting.
 */
class WholesaleInventoryController extends Controller
{
    // ---- Warehouses --------------------------------------------------------

    /**
     * Warehouses / branches with their stock quantity and valuation. The
     * undivided warehouse pool (global stock not allocated to a branch) is
     * reported as a synthetic row with branch_id = null.
     */
    public function warehouses()
    {
        $products = Product::where('is_active', true)
            ->where('tracks_stock', true)
            ->where(Setting::activeBusinessScope())
            ->get(['id', 'purchase_price', 'avg_cost', 'stock_quantity']);

        $productCost = $products->mapWithKeys(fn ($p) => [$p->id => $p->costPrice()]);
        $totalQty = (float) $products->sum('stock_quantity');
        $totalValue = round($products->sum(fn ($p) => (float) $p->stock_quantity * $p->costPrice()), 2);

        $branches = Branch::orderBy('name')->get();
        $rows = $branches->map(function (Branch $b) use ($productCost) {
            $stocks = BranchStock::where('branch_id', $b->id)->whereIn('product_id', $productCost->keys())->get();
            $qty = (float) $stocks->sum('quantity');
            $value = round($stocks->sum(fn ($s) => (float) $s->quantity * (float) ($productCost[$s->product_id] ?? 0)), 2);

            return [
                'id' => $b->id,
                'name' => $b->name,
                'code' => $b->code,
                'is_warehouse' => (bool) $b->is_warehouse,
                'is_active' => (bool) $b->is_active,
                'units' => round($qty, 3),
                'value' => $value,
                'product_count' => $stocks->where('quantity', '>', 0)->count(),
            ];
        })->values();

        $allocated = round((float) BranchStock::whereIn('product_id', $productCost->keys())->sum('quantity'), 3);
        $poolQty = round(max(0, $totalQty - $allocated), 3);

        $rows->prepend([
            'id' => null,
            'name' => 'Main Warehouse (pool)',
            'code' => 'POOL',
            'is_warehouse' => true,
            'is_active' => true,
            'units' => $poolQty,
            'value' => round($poolQty * (float) ($products->avg(fn ($p) => $p->costPrice()) ?? 0), 2),
            'product_count' => $products->where('stock_quantity', '>', 0)->count(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Warehouses',
            'data' => [
                'warehouses' => $rows,
                'total_units' => round($totalQty, 3),
                'total_value' => $totalValue,
            ],
        ]);
    }

    public function storeWarehouse(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'code' => 'nullable|string|max:20|unique:branches,code',
            'address' => 'nullable|string|max:300',
            'phone' => 'nullable|string|max:40',
            'is_warehouse' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
        ]);

        $branch = Branch::create([
            ...$data,
            'is_warehouse' => $data['is_warehouse'] ?? true,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json(['success' => true, 'message' => 'Warehouse created', 'data' => $branch], 201);
    }

    public function updateWarehouse(Request $request, Branch $branch)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:150',
            'code' => 'nullable|string|max:20|unique:branches,code,'.$branch->id,
            'address' => 'nullable|string|max:300',
            'phone' => 'nullable|string|max:40',
            'is_warehouse' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
        ]);
        $branch->update($data);

        return response()->json(['success' => true, 'message' => 'Warehouse updated', 'data' => $branch->fresh()]);
    }

    // ---- Batches / expiry --------------------------------------------------

    public function batches(Request $request)
    {
        $today = now()->startOfDay();

        $rows = ProductBatch::with('product:id,name,sku', 'branch:id,name')
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->when($request->filled('product_id'), fn ($q) => $q->where('product_id', $request->integer('product_id')))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->when($request->filled('q'), function ($q) use ($request) {
                $s = $request->string('q');
                $q->where(fn ($w) => $w->where('batch_number', 'like', "%{$s}%")
                    ->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%")));
            })
            ->when($request->filled('status'), function ($q) use ($request, $today) {
                $status = $request->string('status');
                if ($status === 'expired') {
                    $q->whereNotNull('expiry_date')->whereDate('expiry_date', '<', $today);
                } elseif ($status === 'expiring_7') {
                    $q->whereDate('expiry_date', '>=', $today)->whereDate('expiry_date', '<=', $today->copy()->addDays(7));
                } elseif ($status === 'expiring_30') {
                    $q->whereDate('expiry_date', '>=', $today)->whereDate('expiry_date', '<=', $today->copy()->addDays(30));
                } elseif ($status === 'expiring_90') {
                    $q->whereDate('expiry_date', '>=', $today)->whereDate('expiry_date', '<=', $today->copy()->addDays(90));
                } elseif ($status === 'recalled') {
                    $q->whereNotNull('recalled_at');
                }
            })
            ->orderByRaw('expiry_date is null, expiry_date asc')
            ->limit(500)
            ->get()
            ->map(function (ProductBatch $b) use ($today) {
                $days = $b->expiry_date ? (int) $today->diffInDays($b->expiry_date->copy()->startOfDay(), false) : null;

                return [
                    'id' => $b->id,
                    'product_id' => $b->product_id,
                    'product' => $b->product?->name,
                    'sku' => $b->product?->sku,
                    'branch_id' => $b->branch_id,
                    'branch' => $b->branch?->name,
                    'batch_number' => $b->batch_number,
                    'expiry_date' => $b->expiry_date?->toDateString(),
                    'days_to_expiry' => $days,
                    'quantity' => (float) $b->quantity,
                    'cost_price' => (float) $b->cost_price,
                    'stock_value' => round((float) $b->quantity * (float) $b->cost_price, 2),
                    'is_expired' => $days !== null && $days < 0,
                    'is_recalled' => $b->isRecalled(),
                    'is_quarantined' => $b->isQuarantined(),
                ];
            });

        return response()->json(['success' => true, 'message' => 'Batches', 'data' => $rows]);
    }

    /**
     * Expiry management summary: expired / 0-7 / 8-30 / 31-90 / 90+ buckets
     * with quantities and stock value.
     */
    public function expirySummary()
    {
        $today = now()->startOfDay();
        $batches = ProductBatch::whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->where('quantity', '>', 0)
            ->get();

        $buckets = [
            'expired' => ['count' => 0, 'quantity' => 0.0, 'value' => 0.0],
            'days_0_7' => ['count' => 0, 'quantity' => 0.0, 'value' => 0.0],
            'days_8_30' => ['count' => 0, 'quantity' => 0.0, 'value' => 0.0],
            'days_31_90' => ['count' => 0, 'quantity' => 0.0, 'value' => 0.0],
            'days_90_plus' => ['count' => 0, 'quantity' => 0.0, 'value' => 0.0],
            'no_expiry' => ['count' => 0, 'quantity' => 0.0, 'value' => 0.0],
        ];

        foreach ($batches as $b) {
            $days = $b->expiry_date ? (int) $today->diffInDays($b->expiry_date->copy()->startOfDay(), false) : null;
            $key = match (true) {
                $days === null => 'no_expiry',
                $days < 0 => 'expired',
                $days <= 7 => 'days_0_7',
                $days <= 30 => 'days_8_30',
                $days <= 90 => 'days_31_90',
                default => 'days_90_plus',
            };
            $buckets[$key]['count']++;
            $buckets[$key]['quantity'] = round($buckets[$key]['quantity'] + (float) $b->quantity, 3);
            $buckets[$key]['value'] = round($buckets[$key]['value'] + (float) $b->quantity * (float) $b->cost_price, 2);
        }

        return response()->json(['success' => true, 'message' => 'Expiry summary', 'data' => $buckets]);
    }

    // ---- Purchase forecasting ----------------------------------------------

    /**
     * Suggest purchase quantities from recent sales velocity:
     *   suggested = avg_daily_sales × (lead_days + safety_days)
     *               + reorder_level − on_hand
     */
    public function purchaseForecast(Request $request)
    {
        $data = $request->validate([
            'days' => 'nullable|integer|min:1|max:365',
            'lead_days' => 'nullable|integer|min:0|max:365',
            'safety_days' => 'nullable|integer|min:0|max:365',
        ]);

        $days = (int) ($data['days'] ?? 30);
        $leadDays = (int) ($data['lead_days'] ?? 7);
        $safetyDays = (int) ($data['safety_days'] ?? 7);
        $since = now()->subDays($days)->startOfDay();

        $products = Product::where('is_active', true)
            ->where('tracks_stock', true)
            ->where(Setting::activeBusinessScope())
            ->get(['id', 'name', 'sku', 'stock_quantity', 'purchase_price', 'low_stock_threshold']);

        $sold = PosOrderItem::join('pos_orders', 'pos_orders.id', '=', 'pos_order_items.pos_order_id')
            ->where('pos_orders.status', 'paid')
            ->where('pos_orders.created_at', '>=', $since)
            ->whereIn('pos_order_items.product_id', $products->pluck('id'))
            ->groupBy('pos_order_items.product_id')
            ->selectRaw('pos_order_items.product_id, SUM(pos_order_items.quantity) as units')
            ->pluck('units', 'product_id');

        $rows = $products->map(function (Product $p) use ($sold, $days, $leadDays, $safetyDays) {
            $units = (float) ($sold[$p->id] ?? 0);
            $avgDaily = $units / $days;
            $onHand = (float) $p->stock_quantity;
            $reorderLevel = (float) $p->low_stock_threshold;
            $target = $avgDaily * ($leadDays + $safetyDays) + $reorderLevel;
            $suggested = max(0, (int) ceil($target - $onHand));
            $coverDays = $avgDaily > 0 ? round($onHand / $avgDaily, 1) : null;

            return [
                'product_id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'units_sold' => round($units, 3),
                'avg_daily_sales' => round($avgDaily, 3),
                'on_hand' => round($onHand, 3),
                'reorder_level' => round($reorderLevel, 3),
                'stock_cover_days' => $coverDays,
                'suggested_quantity' => $suggested,
                'estimated_cost' => round($suggested * (float) $p->purchase_price, 2),
            ];
        })->filter(fn ($r) => $r['suggested_quantity'] > 0)
            ->sortByDesc('estimated_cost')
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Purchase forecast',
            'data' => [
                'days' => $days,
                'lead_days' => $leadDays,
                'safety_days' => $safetyDays,
                'rows' => $rows,
                'total_estimated_cost' => round((float) $rows->sum('estimated_cost'), 2),
            ],
        ]);
    }
}
