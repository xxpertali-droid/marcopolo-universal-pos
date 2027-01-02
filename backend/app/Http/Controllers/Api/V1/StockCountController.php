<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Models\BranchStock;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\StockCount;
use App\Models\StockCountItem;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockCountController extends Controller
{
    use HandlesBulkActions;
    /**
     * List stock counts (newest first), with branch/user/item count + variance.
     * Admin-only (a stocktake is a sensitive inventory operation).
     */
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 15), 1), 100);

        $paginator = StockCount::with(['branch:id,name', 'user:id,name'])
            ->withCount('items')
            ->withSum('items as variance_sum', 'variance')
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->latest()
            ->paginate($per)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Stock counts retrieved',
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
     * Start a count: snapshot on-hand per active-business product. A branch_id
     * counts that store's inventory; no branch counts the global product pool.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
            'notes' => 'nullable|string|max:255',
        ]);

        // Branch-restricted users may only count their own branch; a count
        // without a branch (global pool) is reserved for all-branches users.
        $user = $request->user();
        if ($user && $user->scopedBranchId() !== null) {
            $requested = $data['branch_id'] ?? null;
            if ($requested !== null && (int) $requested !== $user->scopedBranchId()) {
                abort(403, 'You can only run stock counts for your own branch.');
            }
            $data['branch_id'] = $user->scopedBranchId();
        }

        $count = DB::transaction(function () use ($request, $data) {
            $count = StockCount::create([
                'branch_id' => $data['branch_id'] ?? null,
                'user_id' => $request->user()->id,
                'status' => 'open',
                'notes' => $data['notes'] ?? null,
                'started_at' => now(),
            ]);

            $products = Product::where(Setting::activeBusinessScope())->where('is_active', true)->get();
            // Preload the branch's ledger allocation and legacy store-wise row so
            // the snapshot is two queries, not two per product.
            $allocations = empty($data['branch_id']) ? collect() : BranchStock::where('branch_id', $data['branch_id'])
                ->pluck('quantity', 'product_id');
            $inventoryRows = empty($data['branch_id']) ? collect() : Inventory::where('branch_id', $data['branch_id'])
                ->pluck('quantity', 'product_id');
            foreach ($products as $product) {
                $system = round((float) $product->stock_quantity, 3);
                if (! empty($data['branch_id'])) {
                    // A branch's real on-hand is its branch_stock allocation (kept
                    // current by purchases, sales, adjustments and transfers). The
                    // legacy store-wise `inventory` row is only a fallback for
                    // branches that have never been allocated stock through the
                    // ledger.
                    $allocated = $allocations[$product->id] ?? null;
                    $system = round((float) ($allocated ?? $inventoryRows[$product->id] ?? 0), 3);
                }
                StockCountItem::create([
                    'stock_count_id' => $count->id,
                    'product_id' => $product->id,
                    'system_quantity' => $system,
                    'counted_quantity' => null,
                    'variance' => 0,
                ]);
            }

            return $count;
        });

        return response()->json([
            'success' => true,
            'message' => 'Stock count started — '.$count->items()->count().' products snapshotted',
            'data' => $count->load('items.product:id,name,sku', 'branch:id,name'),
        ], 201);
    }

    public function show(StockCount $stockCount)
    {
        return response()->json([
            'success' => true,
            'message' => 'Stock count retrieved',
            'data' => $stockCount->load('items.product:id,name,sku,business_type', 'branch:id,name', 'user:id,name'),
        ]);
    }

    /**
     * Record a counted quantity for one product line. Only while the count is
     * open. Variance is recomputed immediately so the UI can show the delta.
     */
    public function updateItem(Request $request, StockCount $stockCount, StockCountItem $item)
    {
        if ($stockCount->status !== 'open') {
            return response()->json(['success' => false, 'message' => 'This stock count is already closed.'], 422);
        }
        if ($item->stock_count_id !== $stockCount->id) {
            return response()->json(['success' => false, 'message' => 'Item does not belong to this count.'], 422);
        }

        $data = $request->validate(['counted_quantity' => 'required|numeric|min:0']);
        $counted = round((float) $data['counted_quantity'], 3);

        $item->update([
            'counted_quantity' => $counted,
            'variance' => round($counted - (float) $item->system_quantity, 3),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Counted quantity recorded',
            'data' => $item->load('product:id,name,sku'),
        ]);
    }

    /**
     * Finalize the count. For every line with a recorded count and a non-zero
     * variance, on-hand is corrected to the counted value via a 'stocktake'
     * adjustment (store-wise: Inventory for a branch count, global pool
     * otherwise). The audit trail records each correction.
     */
    public function complete(Request $request, StockCount $stockCount)
    {
        if ($stockCount->status !== 'open') {
            return response()->json(['success' => false, 'message' => 'This stock count is already closed.'], 422);
        }

        DB::transaction(function () use ($request, $stockCount) {
            $stockCount->load('items');
            $adjusted = 0;

            foreach ($stockCount->items as $item) {
                if ($item->counted_quantity === null) {
                    continue; // not counted — leave on-hand unchanged
                }
                $delta = round((float) $item->variance, 3);
                if (abs($delta) < 0.0005) {
                    continue;
                }

                $product = Product::find($item->product_id);
                if (! $product) {
                    continue;
                }

                if ($stockCount->branch_id) {
                    $inv = Inventory::where('branch_id', $stockCount->branch_id)
                        ->where('product_id', $product->id)->first();
                    $hadInventoryRow = $inv !== null;
                    if ($inv) {
                        $inv->update(['quantity' => round((float) $item->counted_quantity, 3)]);
                    } else {
                        Inventory::create([
                            'branch_id' => $stockCount->branch_id,
                            'product_id' => $product->id,
                            'quantity' => round((float) $item->counted_quantity, 3),
                        ]);
                    }

                    // The counted branch holds a real allocation (or has no legacy
                    // inventory row at all): correct the actual on-hand ledger so
                    // products.stock_quantity and branch_stock move together and
                    // the POS sees the corrected quantity. Only a legacy
                    // inventory-only row (no allocation) is corrected in place.
                    $allocation = BranchStock::where('branch_id', $stockCount->branch_id)
                        ->where('product_id', $product->id)->first();
                    $applyToLedger = ($allocation !== null || ! $hadInventoryRow)
                        && ((float) $product->stock_quantity + $delta) >= 0;

                    if ($applyToLedger) {
                        $product->adjustStock(
                            $delta,
                            'stocktake',
                            'Stock count #'.$stockCount->id,
                            $request->user()->id,
                            $stockCount->branch_id
                        );
                    } else {
                        StockAdjustment::create([
                            'product_id' => $product->id,
                            'user_id' => $request->user()->id,
                            'branch_id' => $stockCount->branch_id,
                            'type' => 'stocktake',
                            'quantity_change' => $delta,
                            'stock_before' => round((float) $item->system_quantity, 3),
                            'stock_after' => round((float) $item->counted_quantity, 3),
                            'reason' => 'Stock count #'.$stockCount->id,
                        ]);
                    }
                } else {
                    $product->adjustStock($delta, 'stocktake', 'Stock count #'.$stockCount->id, $request->user()->id, $stockCount->branch_id ?? $request->user()->branch_id);
                }
                $adjusted++;
            }

            $stockCount->update(['status' => 'completed', 'completed_at' => now()]);
            $stockCount->adjusted_lines = $adjusted;
        });

        return response()->json([
            'success' => true,
            'message' => 'Stock count completed — variance applied',
            'data' => $stockCount->fresh()->load('items.product:id,name,sku', 'branch:id,name'),
        ]);
    }

    /**
     * Cancel an open count without touching stock.
     */
    public function cancel(StockCount $stockCount)
    {
        if ($stockCount->status !== 'open') {
            return response()->json(['success' => false, 'message' => 'This stock count is already closed.'], 422);
        }

        $stockCount->update(['status' => 'cancelled', 'completed_at' => now()]);

        return response()->json([
            'success' => true,
            'message' => 'Stock count cancelled — no stock was changed',
            'data' => $stockCount->fresh(),
        ]);
    }

    public function destroy(StockCount $stockCount)
    {
        if ($stockCount->status !== 'open') {
            return response()->json(['success' => false, 'message' => 'Only an open stock count can be deleted.'], 422);
        }

        $stockCount->delete();

        return response()->json(['success' => true, 'message' => 'Stock count deleted']);
    }

    /**
     * Bulk stock-count actions (admin). Stock counts are operational snapshots,
     * not financial history; only OPEN counts can be deleted/cancelled (a
     * completed count has already adjusted stock). Scoped via the count's items'
     * products belonging to the active business type.
     * Supported: delete, cancel.
     */
    public function bulk(Request $request)
    {
        $query = StockCount::query()
            ->whereHas('items.product', fn ($q) => $q->where(Setting::activeBusinessScope()));

        return $this->bulkAction($request, $query, [
            'delete' => function (Collection $rows) {
                $deleted = 0;
                $skipped = [];
                foreach ($rows as $row) {
                    if ($row->status !== 'open') {
                        $skipped[] = $row->id;
                        continue;
                    }
                    $row->delete();
                    $deleted++;
                }

                return ['processed' => $deleted, 'skipped' => $skipped];
            },
            'cancel' => function (Collection $rows) {
                $cancelled = 0;
                $skipped = [];
                foreach ($rows as $row) {
                    if ($row->status !== 'open') {
                        $skipped[] = $row->id;
                        continue;
                    }
                    $row->update(['status' => 'cancelled', 'completed_at' => now()]);
                    $cancelled++;
                }

                return ['processed' => $cancelled, 'skipped' => $skipped];
            },
        ], 'stock counts', null);
    }
}
