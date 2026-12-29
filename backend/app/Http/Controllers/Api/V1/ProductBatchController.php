<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductBatch;
use Illuminate\Http\Request;

class ProductBatchController extends Controller
{
    use GuardsBusinessType;

    public function index(Product $product)
    {
        $this->assertProductInActiveBusiness($product);

        return response()->json([
            'success' => true,
            'message' => 'Batches retrieved',
            'data' => $product->batches()
                ->withCount('serials')
                ->orderByRaw('recalled_at is not null')
                ->orderByRaw('expiry_date is null, expiry_date asc')
                ->orderBy('id')
                ->get()
                ->map(fn (ProductBatch $b) => array_merge($b->toArray(), [
                    'is_recalled' => $b->isRecalled(),
                ])),
        ]);
    }

    public function store(Request $request, Product $product)
    {
        $this->assertProductInActiveBusiness($product);
        $data = $request->validate($this->rules());

        // A manufacturing date after the expiry date is an impossible lot — the
        // expiry safety engine would otherwise treat it as already expired.
        if (! empty($data['manufacturing_date']) && ! empty($data['expiry_date'])
            && strtotime($data['manufacturing_date']) > strtotime($data['expiry_date'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'manufacturing_date' => 'The manufacturing date cannot be after the expiry date.',
            ]);
        }

        $quantity = round((float) $data['quantity'], 3);

        $batch = $product->batches()->create([
            ...$data,
            'quantity' => $quantity,
            'received_at' => now(),
        ]);

        // Add the batch quantity onto the product's aggregate stock.
        if ($quantity > 0) {
            $product->adjustStock($quantity, 'restock', 'Batch received '.($data['batch_number'] ?? ''), $request->user()->id, $request->user()->branch_id);
        }

        return response()->json([
            'success' => true,
            'message' => 'Batch added',
            'data' => $batch->fresh(),
        ], 201);
    }

    public function update(Request $request, ProductBatch $batch)
    {
        $this->assertProductInActiveBusiness($batch->product);
        $data = $request->validate($this->rules());

        if (! empty($data['manufacturing_date']) && ! empty($data['expiry_date'])
            && strtotime($data['manufacturing_date']) > strtotime($data['expiry_date'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'manufacturing_date' => 'The manufacturing date cannot be after the expiry date.',
            ]);
        }

        $oldQty = round((float) $batch->quantity, 3);
        $batch->update($data);
        $newQty = round((float) $batch->quantity, 3);

        // Mirror the batch quantity change onto the product's aggregate stock.
        if ($newQty !== $oldQty) {
            $product = $batch->product;
            $product->adjustStock(
                $newQty - $oldQty,
                $newQty > $oldQty ? 'restock' : 'adjustment',
                'Batch edit',
                $request->user()->id,
                $request->user()->branch_id
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Batch updated',
            'data' => $batch->fresh(),
        ]);
    }

    public function destroy(ProductBatch $batch)
    {
        $this->assertProductInActiveBusiness($batch->product);
        $qty = round((float) $batch->quantity, 3);
        $product = $batch->product;
        $batch->delete();
        if ($qty > 0 && $product) {
            $product->adjustStock(-$qty, 'adjustment', 'Batch removed', null, null);
        }

        return response()->json([
            'success' => true,
            'message' => 'Batch deleted',
        ]);
    }

    /**
     * Recall / quarantine a batch lot. The lot can no longer be sold (it is
     * excluded from the FEFO sale pool) and its remaining units are removed
     * from the product's aggregate stock so it can never be dispensed again.
     * Idempotent: recalling an already-recalled batch is a no-op.
     */
    public function recall(Request $request, ProductBatch $batch)
    {
        $this->assertProductInActiveBusiness($batch->product);

        if ($batch->isRecalled()) {
            return response()->json([
                'success' => true,
                'message' => 'Batch was already recalled',
                'data' => $batch->fresh(),
            ]);
        }

        $data = $request->validate([
            'reason' => 'nullable|string|max:255',
        ]);

        $product = $batch->product;
        $remaining = round((float) $batch->quantity, 3);

        $batch->update([
            'recalled_at' => now(),
            'recall_reason' => $data['reason'] ?? null,
            'quantity' => 0,
        ]);

        // Pull the quarantined units out of the aggregate stock so they can
        // never be sold through the non-batch fallback path either.
        if ($remaining > 0 && $product) {
            $product->adjustStock(-$remaining, 'adjustment', 'Batch recalled '.($batch->batch_number ?? $batch->id), $request->user()?->id, null);
        }

        return response()->json([
            'success' => true,
            'message' => 'Batch recalled — remaining units quarantined',
            'data' => $batch->fresh(),
        ]);
    }

    /**
     * Reverse a recall: put the batch back in the sellable pool. Only the
     * batch's recorded (quarantined) quantity is restored. Requires a quantity
     * because the recalled units were removed from stock when the recall ran.
     */
    public function unrecall(Request $request, ProductBatch $batch)
    {
        $this->assertProductInActiveBusiness($batch->product);

        if (! $batch->isRecalled()) {
            return response()->json([
                'success' => true,
                'message' => 'Batch is not recalled',
                'data' => $batch->fresh(),
            ]);
        }

        $data = $request->validate([
            'quantity' => 'required|numeric|min:0.001',
        ]);

        $product = $batch->product;
        $qty = round((float) $data['quantity'], 3);

        $batch->update([
            'recalled_at' => null,
            'recall_reason' => null,
            'quantity' => $qty,
        ]);

        if ($product) {
            $product->adjustStock($qty, 'restock', 'Batch recall reversed '.($batch->batch_number ?? $batch->id), $request->user()?->id, null);
        }

        return response()->json([
            'success' => true,
            'message' => 'Batch recall reversed',
            'data' => $batch->fresh(),
        ]);
    }

    private function rules(): array
    {
        return [
            'batch_number' => 'nullable|string|max:64',
            'manufacturing_date' => 'nullable|date',
            'expiry_date' => 'nullable|date',
            'cost_price' => 'nullable|numeric|min:0',
            'selling_price' => 'nullable|numeric|min:0',
            'storage_requirement' => 'nullable|string|max:120',
            'requires_cold_chain' => 'nullable|boolean',
            'location' => 'nullable|string|max:120',
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'quantity' => 'required|numeric|min:0',
        ];
    }
}
