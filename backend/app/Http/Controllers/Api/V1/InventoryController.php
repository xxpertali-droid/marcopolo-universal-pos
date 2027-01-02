<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Models\Inventory;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InventoryController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;
    /**
     * Store-wise inventory, filterable by store, product, and low-stock state.
     * Available to both roles (read). Only the ACTIVE business's products
     * surface, mirroring the rest of the catalog.
     */
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 15), 1), 100);

        $query = Inventory::with(['product:id,name,sku,business_type,low_stock_threshold', 'branch:id,name'])
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->when($request->filled('product_id'), fn ($q) => $q->where('product_id', $request->integer('product_id')))
            ->when($request->boolean('low_stock'), fn ($q) => $q->lowStock())
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = $request->string('search');
                $q->whereHas('product', fn ($p) => $p->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%"));
            })
            ->orderBy('branch_id')->orderBy('product_id');

        $paginator = $query->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Inventory retrieved',
            'data' => [
                'items' => $paginator->items(),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    /**
     * Low-stock summary across all stores (quick dashboard tile).
     */
    public function lowStock(Request $request)
    {
        $items = Inventory::with(['product:id,name,sku', 'branch:id,name'])
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->lowStock()
            ->orderByDesc('product_id')
            ->limit(100)
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Low stock items retrieved',
            'data' => $items,
        ]);
    }

    /**
     * Out-of-stock summary across all stores (zero on-hand). Distinct from
     * low-stock: an item can be low-stock (below its reorder level) but still
     * have units on hand, whereas out-of-stock means nothing sellable remains.
     */
    public function outOfStock(Request $request)
    {
        $items = Inventory::with(['product:id,name,sku', 'branch:id,name'])
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->outOfStock()
            ->orderByDesc('product_id')
            ->limit(100)
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Out-of-stock items retrieved',
            'data' => $items,
        ]);
    }

    /**
     * Inventory valuation: on-hand stock valued at purchase cost, per store
     * and in total. Uses the ACTIVE business's products only.
     */
    public function valuation(Request $request)
    {
        $rows = Inventory::with(['product:id,name,sku,purchase_price', 'branch:id,name'])
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->get()
            ->map(function (Inventory $i) {
                $cost = (float) ($i->product?->purchase_price ?? 0);
                $qty = round((float) $i->quantity, 3);
                return [
                    'id' => $i->id,
                    'branch_id' => $i->branch_id,
                    'branch' => $i->branch?->name,
                    'product_id' => $i->product_id,
                    'product' => $i->product?->name,
                    'sku' => $i->product?->sku,
                    'quantity' => $qty,
                    'unit_cost' => number_format($cost, 2, '.', ''),
                    'value' => number_format(round($qty * $cost, 2), 2, '.', ''),
                ];
            });

        $total = number_format($rows->sum(fn ($r) => (float) $r['value']), 2, '.', '');

        $byBranch = $rows->groupBy('branch_id')->map(fn ($group, $branchId) => [
            'branch_id' => $branchId,
            'branch' => $group->first()['branch'],
            'value' => number_format(round($group->sum(fn ($r) => (float) $r['value']), 2), 2, '.', ''),
        ])->values();

        return response()->json([
            'success' => true,
            'message' => 'Inventory valuation retrieved',
            'data' => [
                'total_value' => $total,
                'by_branch' => $byBranch,
                'items' => $rows,
            ],
        ]);
    }

    /**
     * Update on-hand quantity, reserved stock, or the reorder level for one
     * store×product row (admin only). Reserved stock can never exceed on-hand.
     */
    public function update(Request $request, Inventory $inventory)
    {
        // Inventory rows carry no business_type — ownership is derived from the
        // product they stock (same rule the index/bulk scoping uses).
        if ($inventory->product) {
            $this->assertProductInActiveBusiness($inventory->product);
        }

        $data = $request->validate([
            'quantity' => 'sometimes|numeric|min:0',
            'reserved_quantity' => 'sometimes|numeric|min:0',
            'reorder_level' => 'sometimes|numeric|min:0',
        ]);

        $quantity = round((float) ($data['quantity'] ?? $inventory->quantity), 3);
        $reserved = round((float) ($data['reserved_quantity'] ?? $inventory->reserved_quantity), 3);

        if ($reserved > $quantity) {
            return response()->json([
                'success' => false,
                'message' => 'Reserved stock cannot exceed on-hand quantity.',
            ], 422);
        }

        $inventory->update([
            'quantity' => $quantity,
            'reserved_quantity' => $reserved,
            'reorder_level' => round((float) ($data['reorder_level'] ?? $inventory->reorder_level), 3),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Inventory updated',
            'data' => $inventory->fresh(['product:id,name,sku', 'branch:id,name']),
        ]);
    }

    /**
     * Adjust on-hand stock by a delta at one store (stocktake correction),
     * optionally reserving the difference. Never allows stock below zero.
     */
    public function adjust(Request $request, Inventory $inventory)
    {
        if ($inventory->product) {
            $this->assertProductInActiveBusiness($inventory->product);
        }

        $data = $request->validate([
            'delta' => 'required|numeric|not_in:0',
            'reason' => 'nullable|string|max:255',
        ]);

        $delta = round((float) $data['delta'], 3);
        $after = round((float) $inventory->quantity + $delta, 3);

        if ($after < 0) {
            return response()->json([
                'success' => false,
                'message' => 'Adjustment would make on-hand stock negative.',
            ], 422);
        }

        $inventory->update(['quantity' => $after]);

        return response()->json([
            'success' => true,
            'message' => 'Inventory adjusted',
            'data' => $inventory->fresh(['product:id,name,sku', 'branch:id,name']),
        ]);
    }

    /**
     * Bulk inventory actions (admin). Scoped to rows whose product belongs to the
     * active business type. Supported: edit (reorder_level / branch_id /
     * reserved_quantity) and set-stock-status (in_stock / low_stock /
     * out_of_stock → translated into a quantity change).
     *
     * Only the reorder level is safely editable in bulk; quantity changes are
     * done through explicit stock adjustments so every movement stays auditable.
     */
    public function bulk(Request $request)
    {
        $query = Inventory::query()
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()));

        return $this->bulkAction($request, $query, [
            'edit' => fn (Collection $rows) => $this->bulkEditAction($request, $rows, [
                'reorder_level' => ['type' => 'number'],
                'branch_id' => ['type' => 'fk', 'model' => \App\Models\Branch::class, 'scope' => null],
            ]),
        ], 'inventory', null);
    }

    /**
     * Stock movement history for the ACTIVE business — every unit that moved in
     * or out of stock, from every source, in one auditable timeline:
     *   • sales   (pos_order_items → pos_orders, signed negative)
     *   • purchases (purchase_items → purchases, signed positive)
     *   • adjustments (stock_adjustments header + batch lines; the type is
     *     preserved: initial / restock / adjustment / refund / production /
     *     stocktake / damage …)
     *   • transfers (stock_transfers → transfer_out at the source, transfer_in
     *     at the destination)
     * No new tables are introduced: this reads the movement data the app already
     * writes, so it is a pure report and cannot drift from actual stock.
     *
     * Filters: product_id, branch_id, from, to (Y-m-d), types (comma list).
     * Admin-only (a financial audit view).
     */
    public function movements(Request $request)
    {
        $data = $request->validate([
            'product_id' => 'nullable|integer|exists:products,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'types' => 'nullable|string|max:255',
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        $active = Setting::activeBusinessType();
        $productId = $data['product_id'] ?? null;
        $branchId = $data['branch_id'] ?? null;
        $from = $data['from'] ?? null;
        $to = isset($data['to']) ? $data['to'].' 23:59:59' : null;
        $types = ($data['types'] ?? null)
            ? array_filter(array_map('trim', explode(',', strtolower($data['types']))))
            : null;

        // Business scope closure (products are the attribution key).
        $scope = fn ($q) => $q->where(fn ($p) => $p->where('products.business_type', $active)->orWhereNull('products.business_type'));
        // Reusable date-window on a datetime/timestamp column.
        $dateWindow = function ($q, string $col) use ($from, $to) {
            if ($from) {
                $q->where($col, '>=', $from.' 00:00:00');
            }
            if ($to) {
                $q->where($col, '<=', $to);
            }
        };

        $movements = [];

        // ── 1. SALES ──────────────────────────────────────────────────────────
        $saleQ = DB::table('pos_order_items')
            ->join('pos_orders', 'pos_order_items.pos_order_id', '=', 'pos_orders.id')
            ->join('products', 'pos_order_items.product_id', '=', 'products.id')
            ->leftJoin('branches', 'pos_orders.branch_id', '=', 'branches.id')
            ->leftJoin('users', 'pos_orders.user_id', '=', 'users.id')
            ->whereNotNull('pos_order_items.product_id')
            ->whereIn('pos_orders.status', ['paid', 'pending'])
            ->where($scope)
            ->when($productId, fn ($q) => $q->where('products.id', $productId))
            ->when($branchId, fn ($q) => $q->where('pos_orders.branch_id', $branchId))
            ->select(
                'pos_orders.created_at as date',
                'pos_orders.id as source_id',
                'pos_orders.order_number as reference',
                'products.id as product_id', 'products.name as product', 'products.sku',
                'pos_orders.branch_id', 'branches.name as branch',
                'pos_order_items.quantity as qty', 'users.name as by'
            );
        $dateWindow($saleQ, 'pos_orders.created_at');
        foreach ($saleQ->get() as $row) {
            if ($types && ! in_array('sale', $types)) {
                continue;
            }
            $movements[] = $this->movementRow($row, 'sale', -1 * (float) $row->qty, null);
        }

        // ── 2. PURCHASES ──────────────────────────────────────────────────────
        $purchaseQ = DB::table('purchase_items')
            ->join('purchases', 'purchase_items.purchase_id', '=', 'purchases.id')
            ->join('products', 'purchase_items.product_id', '=', 'products.id')
            ->leftJoin('users', 'purchases.user_id', '=', 'users.id')
            ->whereNotNull('purchase_items.product_id')
            ->where('purchases.status', '!=', 'cancelled')
            ->where($scope)
            ->when($productId, fn ($q) => $q->where('products.id', $productId))
            ->select(
                'purchases.purchase_date as date',
                'purchases.id as source_id',
                'purchases.reference as reference',
                'products.id as product_id', 'products.name as product', 'products.sku',
                DB::raw('NULL as branch_id'), DB::raw('NULL as branch'),
                'purchase_items.received_quantity as qty', 'users.name as by'
            );
        if ($from) {
            $purchaseQ->where('purchases.purchase_date', '>=', $from);
        }
        if ($to) {
            $purchaseQ->where('purchases.purchase_date', '<=', substr($to, 0, 10));
        }
        foreach ($purchaseQ->get() as $row) {
            if ($types && ! in_array('purchase', $types)) {
                continue;
            }
            $movements[] = $this->movementRow($row, 'purchase', round((float) $row->qty, 3), null);
        }

        // ── 3. ADJUSTMENTS (single-product header + batch lines) ─────────────
        $adjQ = DB::table('stock_adjustments')
            ->join('products', 'stock_adjustments.product_id', '=', 'products.id')
            ->leftJoin('branches', 'stock_adjustments.branch_id', '=', 'branches.id')
            ->leftJoin('users', 'stock_adjustments.user_id', '=', 'users.id')
            ->whereNotNull('stock_adjustments.product_id')
            ->where($scope)
            ->when($productId, fn ($q) => $q->where('products.id', $productId))
            ->when($branchId, fn ($q) => $q->where('stock_adjustments.branch_id', $branchId))
            ->select(
                'stock_adjustments.created_at as date',
                'stock_adjustments.id as source_id',
                'stock_adjustments.type as adj_type',
                'stock_adjustments.reason as reason',
                'stock_adjustments.reference as reference',
                'products.id as product_id', 'products.name as product', 'products.sku',
                'stock_adjustments.branch_id', 'branches.name as branch',
                'stock_adjustments.quantity_change as qty',
                'stock_adjustments.stock_after as stock_after', 'users.name as by'
            );
        $dateWindow($adjQ, 'stock_adjustments.created_at');
        foreach ($adjQ->get() as $row) {
            if ($types && ! in_array($row->adj_type, $types)) {
                continue;
            }
            $movements[] = $this->movementRow($row, $row->adj_type, round((float) $row->qty, 3), $row->stock_after !== null ? round((float) $row->stock_after, 3) : null, $row->reason);
        }

        $batchQ = DB::table('stock_adjustment_items')
            ->join('stock_adjustments', 'stock_adjustment_items.stock_adjustment_id', '=', 'stock_adjustments.id')
            ->join('products', 'stock_adjustment_items.product_id', '=', 'products.id')
            ->leftJoin('branches', 'stock_adjustments.branch_id', '=', 'branches.id')
            ->leftJoin('users', 'stock_adjustments.user_id', '=', 'users.id')
            ->where($scope)
            ->when($productId, fn ($q) => $q->where('products.id', $productId))
            ->when($branchId, fn ($q) => $q->where('stock_adjustments.branch_id', $branchId))
            ->select(
                'stock_adjustments.created_at as date',
                'stock_adjustments.id as source_id',
                'stock_adjustments.type as adj_type',
                'stock_adjustments.reason as reason',
                'stock_adjustments.reference as reference',
                'products.id as product_id', 'products.name as product', 'products.sku',
                'stock_adjustments.branch_id', 'branches.name as branch',
                'stock_adjustment_items.quantity_change as qty',
                'stock_adjustment_items.stock_after as stock_after', 'users.name as by'
            );
        $dateWindow($batchQ, 'stock_adjustments.created_at');
        foreach ($batchQ->get() as $row) {
            if ($types && ! in_array($row->adj_type, $types)) {
                continue;
            }
            $movements[] = $this->movementRow($row, $row->adj_type, round((float) $row->qty, 3), $row->stock_after !== null ? round((float) $row->stock_after, 3) : null, $row->reason);
        }

        // ── 4. TRANSFERS (one out + one in per transfer) ─────────────────────
        $transferQ = DB::table('stock_transfers')
            ->join('products', 'stock_transfers.product_id', '=', 'products.id')
            ->leftJoin('branches as fb', 'stock_transfers.from_branch_id', '=', 'fb.id')
            ->leftJoin('branches as tb', 'stock_transfers.to_branch_id', '=', 'tb.id')
            ->leftJoin('users', 'stock_transfers.user_id', '=', 'users.id')
            ->where($scope)
            ->when($productId, fn ($q) => $q->where('products.id', $productId))
            ->select(
                'stock_transfers.created_at as date',
                'stock_transfers.id as source_id',
                'stock_transfers.notes as notes',
                'products.id as product_id', 'products.name as product', 'products.sku',
                'stock_transfers.from_branch_id', 'fb.name as from_branch',
                'stock_transfers.to_branch_id', 'tb.name as to_branch',
                'stock_transfers.quantity as qty', 'users.name as by'
            );
        $dateWindow($transferQ, 'stock_transfers.created_at');
        foreach ($transferQ->get() as $row) {
            if (! $types || (in_array('transfer_in', $types) || in_array('transfer', $types))) {
                $movements[] = $this->movementRow($row, 'transfer_in', round((float) $row->qty, 3), null, $row->notes, $row->to_branch_id, $row->to_branch);
            }
            if (! $types || (in_array('transfer_out', $types) || in_array('transfer', $types))) {
                $movements[] = $this->movementRow($row, 'transfer_out', -1 * round((float) $row->qty, 3), null, $row->notes, $row->from_branch_id, $row->from_branch);
            }
        }

        // ── Merge, sort newest-first, paginate in memory ─────────────────────
        usort($movements, fn ($a, $b) => strcmp($b['date'], $a['date']));

        $per = min(max((int) ($data['per_page'] ?? 25), 1), 200);
        $page = max((int) $request->input('page', 1), 1);
        $total = count($movements);
        $slice = array_slice($movements, ($page - 1) * $per, $per);

        return response()->json([
            'success' => true,
            'message' => 'Stock movements retrieved',
            'data' => [
                'items' => array_values($slice),
                'meta' => [
                    'current_page' => $page,
                    'last_page' => (int) ceil($total / $per),
                    'per_page' => $per,
                    'total' => $total,
                ],
                'summary' => [
                    'in' => collect($movements)->sum(fn ($m) => $m['quantity_change'] > 0 ? $m['quantity_change'] : 0),
                    'out' => collect($movements)->sum(fn ($m) => $m['quantity_change'] < 0 ? abs($m['quantity_change']) : 0),
                ],
            ],
        ]);
    }

    /**
     * Normalise a raw movement row into the report shape.
     */
    private function movementRow(object $row, string $type, float $qty, ?float $stockAfter, ?string $reason = null, $branchId = null, ?string $branch = null): array
    {
        $branchId = $branchId ?? ($row->branch_id ?? null);
        $branch = $branch ?? ($row->branch ?? null);

        return [
            'date' => (string) $row->date,
            'type' => $type,
            'source_id' => $row->source_id,
            'reference' => $row->reference ?? null,
            'reason' => $reason ?? ($row->reason ?? null),
            'product_id' => (int) $row->product_id,
            'product' => $row->product,
            'sku' => $row->sku,
            'branch_id' => $branchId !== null ? (int) $branchId : null,
            'branch' => $branch,
            'quantity_change' => $qty,
            'stock_after' => $stockAfter,
            'by' => $row->by ?? null,
        ];
    }

    /**
     * Predictive low-stock signals.
     *
     * For every in-stock product in the ACTIVE business, aggregate the units
     * actually sold over a look-back window and project when stock runs out:
     *
     *   daily_velocity   = units sold in window / window days
     *   days_of_cover    = current stock / daily_velocity   (null = no demand)
     *   recommended_qty  = units to buy so stock covers lead time + safety days
     *   risk             = critical | soon | watch | ok
     *
     * This is a pure read-only aggregation over sales history the app already
     * writes (paid pos_orders + pos_order_items) — no new tables, no schema
     * change. A product with no sales in the window has no velocity and is
     * excluded, so a slow mover is never falsely flagged as about to run out.
     *
     * Risk bands (days of cover vs. the reorder lead time):
     *   critical  cover < lead time           (will run out before a new order lands)
     *   soon      cover < lead time + safety  (runs out within the safety buffer)
     *   watch     cover < 2 × (lead+safety)   (approaching the buffer)
     *   ok        comfortably covered
     *
     * NOTE on `branch_id`: it narrows the SALES window to that branch's orders,
     * but `products.stock_quantity` is a single company-wide on-hand figure (the
     * platform has no per-branch stock column on `products`; per-branch on-hand
     * lives in the separate `inventories` table used by the store-wise views).
     * So a branch-filtered forecast answers "how fast does this branch sell it
     * against the stock we hold overall" — not branch-local cover. Documented
     * rather than silently mixing the two.
     */
    public function forecast(Request $request)
    {
        $data = $request->validate([
            'days' => 'nullable|integer|min:7|max:180',
            'lead_time' => 'nullable|integer|min:0|max:120',
            'safety_days' => 'nullable|integer|min:0|max:60',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'limit' => 'nullable|integer|min:1|max:200',
        ]);

        $days = (int) ($data['days'] ?? 30);
        $lead = (int) ($data['lead_time'] ?? 7);
        $safety = (int) ($data['safety_days'] ?? 3);
        $limit = (int) ($data['limit'] ?? 100);
        $branchId = $data['branch_id'] ?? null;
        $windowStart = now()->subDays($days)->startOfDay();

        // Units sold per product within the window, scoped to the active
        // business through the product (the same attribution key the rest of
        // the catalog uses) and to paid orders only.
        $sold = DB::table('pos_order_items')
            ->join('pos_orders', 'pos_order_items.pos_order_id', '=', 'pos_orders.id')
            ->join('products', 'pos_order_items.product_id', '=', 'products.id')
            ->whereNotNull('pos_order_items.product_id')
            ->where('pos_orders.status', 'paid')
            ->where('pos_orders.created_at', '>=', $windowStart)
            ->when($branchId, fn ($q) => $q->where('pos_orders.branch_id', $branchId))
            ->where(fn ($p) => $p->where('products.business_type', Setting::activeBusinessType())
                ->orWhereNull('products.business_type'))
            ->groupBy('pos_order_items.product_id')
            ->selectRaw('pos_order_items.product_id, SUM(pos_order_items.quantity) as units')
            ->pluck('units', 'pos_order_items.product_id');

        if ($sold->isEmpty()) {
            return response()->json([
                'success' => true,
                'message' => 'No sales history in the window — nothing to forecast.',
                'data' => [
                    'days' => $days, 'lead_time' => $lead, 'safety_days' => $safety,
                    'items' => [], 'summary' => ['critical' => 0, 'soon' => 0, 'watch' => 0],
                ],
            ]);
        }

        $products = \App\Models\Product::with('category:id,name')
            ->whereIn('id', $sold->keys())
            ->where('is_active', true)
            // A non-inventory product (per-head service, etc.) has no stock to
            // run out of, so it is never forecast.
            ->where('tracks_stock', true)
            ->where(Setting::activeBusinessScope())
            ->get();

        $items = [];
        $summary = ['critical' => 0, 'soon' => 0, 'watch' => 0];

        foreach ($products as $p) {
            $units = (float) ($sold[$p->id] ?? 0);
            if ($units <= 0) {
                continue;
            }
            $velocity = round($units / $days, 2);
            $stock = max(0, round((float) $p->stock_quantity, 3));
            $cover = $velocity > 0 ? round($stock / $velocity, 1) : null;

            $reorderPoint = (int) ceil($velocity * ($lead + $safety));
            $recommended = max(0, $reorderPoint - $stock);

            if ($cover === null || $cover >= 2 * ($lead + $safety)) {
                $risk = 'ok';
            } elseif ($cover < $lead) {
                $risk = 'critical';
            } elseif ($cover < $lead + $safety) {
                $risk = 'soon';
            } else {
                $risk = 'watch';
            }

            if ($risk !== 'ok') {
                $summary[$risk]++;
            }

            $items[] = [
                'product_id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'category' => $p->category?->name,
                'stock_quantity' => $stock,
                'low_stock_threshold' => (int) $p->low_stock_threshold,
                'units_sold' => round($units, 3),
                'daily_velocity' => $velocity,
                'days_of_cover' => $cover,
                'reorder_point' => $reorderPoint,
                'recommended_order_qty' => $recommended,
                'risk' => $risk,
            ];
        }

        // Most urgent first: shortest cover, then highest velocity.
        usort($items, function ($a, $b) {
            $rank = ['critical' => 0, 'soon' => 1, 'watch' => 2, 'ok' => 3];
            $byRank = ($rank[$a['risk']] ?? 3) <=> ($rank[$b['risk']] ?? 3);
            if ($byRank !== 0) {
                return $byRank;
            }
            $coverA = $a['days_of_cover'] ?? PHP_FLOAT_MAX;
            $coverB = $b['days_of_cover'] ?? PHP_FLOAT_MAX;

            return $coverA <=> $coverB ?: ($b['daily_velocity'] <=> $a['daily_velocity']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Stock forecast retrieved',
            'data' => [
                'days' => $days,
                'lead_time' => $lead,
                'safety_days' => $safety,
                'items' => array_slice($items, 0, $limit),
                'summary' => $summary,
            ],
        ]);
    }
}
