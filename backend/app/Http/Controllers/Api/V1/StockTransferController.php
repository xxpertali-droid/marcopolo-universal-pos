<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockTransfer;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockTransferController extends Controller
{
    use HandlesBulkActions;

    /**
     * Transfer history (newest first) with product / branch / user names.
     */
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $transfers = StockTransfer::with('product:id,name,sku', 'fromBranch:id,name,code', 'toBranch:id,name,code', 'user:id,name')
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->latest()
            ->paginate($per)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Stock transfers retrieved',
            'data' => [
                'items' => $transfers->items(),
                'meta' => [
                    'current_page' => $transfers->currentPage(),
                    'last_page' => $transfers->lastPage(),
                    'per_page' => $transfers->perPage(),
                    'total' => $transfers->total(),
                ],
            ],
        ]);
    }

    /**
     * Transfer stock between a source and a destination.
     *
     * `from_branch_id` may be null to draw from the warehouse / head-office pool
     * (the global product stock). Branch-to-branch transfers conserve the total.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'product_id' => 'required|exists:products,id',
            'from_branch_id' => 'nullable|exists:branches,id',
            'to_branch_id' => 'required|exists:branches,id|different:from_branch_id',
            'quantity' => 'required|numeric|gt:0',
            'batch_id' => 'nullable|integer|exists:product_batches,id',
            'notes' => 'nullable|string|max:300',
        ]);

        $fromBranch = ($data['from_branch_id'] ?? null) ? Branch::find($data['from_branch_id']) : null;
        $toBranch = Branch::find($data['to_branch_id']);

        try {
            $transfer = DB::transaction(function () use ($request, $data, $fromBranch, $toBranch) {
                $product = Product::with('branchStock')->lockForUpdate()->findOrFail($data['product_id']);

                // Ownership: a transfer can only move the active business's products.
                // Untagged (legacy) products are treated as belonging.
                if (! $this->belongsToActiveBusiness($product->business_type)) {
                    abort(403, 'This product belongs to another business type.');
                }

                $quantity = round((float) $data['quantity'], 3);

                if ($fromBranch) {
                    // Branch → branch: move stock between allocations, total conserved.
                    if (! $product->removeFromBranchStock($fromBranch->id, $quantity)) {
                        throw ValidationException::withMessages([
                            'quantity' => "Insufficient stock at {$fromBranch->name} (available: {$product->availableAt($fromBranch->id)}).",
                        ]);
                    }
                    $product->addToBranchStock($data['to_branch_id'], $quantity);
                } else {
                    // Warehouse → branch: draw from the undivided global pool.
                    // `warehouseAt()` is DERIVED as stock_quantity - sum(branch_stock),
                    // so moving units into a branch allocation already reduces the
                    // pool. Calling adjustStock(-qty) here as well would reduce the
                    // pool by 2×qty — so only the branch allocation is created and
                    // the global total stays conserved.
                    if ($product->warehouseAt() + 0.000001 < $quantity) {
                        throw ValidationException::withMessages([
                            'quantity' => "Insufficient warehouse stock (available: {$product->warehouseAt()}).",
                        ]);
                    }
                    $product->addToBranchStock($data['to_branch_id'], $quantity);
                }

                return StockTransfer::create([
                    'product_id' => $product->id,
                    'from_branch_id' => $fromBranch?->id,
                    'to_branch_id' => $data['to_branch_id'],
                    'quantity' => $quantity,
                    'batch_id' => $data['batch_id'] ?? null,
                    'user_id' => $request->user()->id,
                    'notes' => $data['notes'] ?? null,
                ]);
            });
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Stock transferred',
            'data' => $transfer->load('product:id,name,sku', 'fromBranch:id,name,code', 'toBranch:id,name,code', 'user:id,name'),
        ], 201);
    }

    /**
     * A record belongs to the active business when it is untagged (legacy) or
     * explicitly tagged with the active type. Mirrors GuardsBusinessType.
     */
    private function belongsToActiveBusiness(?string $businessType): bool
    {
        return $businessType === null || $businessType === Setting::activeBusinessType();
    }

    /**
     * Bulk stock-transfer actions (admin only). Scoped to the active business
     * type by HandlesBulkActions (via the product's business tag).
     *
     * Supported actions (whitelisted):
     *   - delete     remove historical transfer rows (history only — does NOT
     *                reverse the stock movement; use a manual adjustment instead)
     */
    public function bulk(Request $request)
    {
        return $this->bulkAction($request, StockTransfer::query(), [
            'delete' => fn (Collection $rows) => $this->bulkDelete($rows),
        ], 'stock transfers');
    }
}
