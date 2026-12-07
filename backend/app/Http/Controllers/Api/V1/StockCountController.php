<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\StockCount;
use App\Models\StockCountItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockCountController extends Controller
{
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

        $count = DB::transaction(function () use ($request, $data) {
            $count = StockCount::create([
                'branch_id' => $data['branch_id'] ?? null,
                'user_id' => $request->user()->id,
                'status' => 'open',
                'notes' => $data['notes'] ?? null,
                'started_at' => now(),
            ]);

            $products = Product::where(Setting::activeBusinessScope())->where('is_active', true)->get();
            foreach ($products as $product) {
                $system = (int) $product->stock_quantity;
                if (! empty($data['branch_id'])) {
                    $system = (int) Inventory::where('branch_id', $data['branch_id'])
                        ->where('product_id', $product->id)->value('quantity') ?? 0;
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

        $data = $request->validate(['counted_quantity' => 'required|integer|min:0']);

        $item->update([
            'counted_quantity' => $data['counted_quantity'],
            'variance' => $data['counted_quantity'] - (int) $item->system_quantity,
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
                $delta = (int) $item->variance;
                if ($delta === 0) {
                    continue;
                }

                $product = Product::find($item->product_id);
                if (! $product) {
                    continue;
                }

                if ($stockCount->branch_id) {
                    $inv = Inventory::where('branch_id', $stockCount->branch_id)
                        ->where('product_id', $product->id)->first();
                    if ($inv) {
                        $inv->update(['quantity' => (int) $item->counted_quantity]);
                    } else {
                        Inventory::create([
                            'branch_id' => $stockCount->branch_id,
                            'product_id' => $product->id,
                            'quantity' => (int) $item->counted_quantity,
                        ]);
                    }
                    StockAdjustment::create([
                        'product_id' => $product->id,
                        'user_id' => $request->user()->id,
                        'branch_id' => $stockCount->branch_id,
                        'type' => 'stocktake',
                        'quantity_change' => $delta,
                        'stock_before' => (int) $item->system_quantity,
                        'stock_after' => (int) $item->counted_quantity,
                        'reason' => 'Stock count #'.$stockCount->id,
                    ]);
                } else {
                    $product->adjustStock($delta, 'stocktake', 'Stock count #'.$stockCount->id, $request->user()->id);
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
}
