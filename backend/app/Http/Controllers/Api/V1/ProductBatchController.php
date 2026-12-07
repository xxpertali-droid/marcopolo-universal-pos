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
            'data' => $product->batches()->withCount('serials')->orderByRaw('expiry_date is null, expiry_date asc')->orderBy('id')->get(),
        ]);
    }

    public function store(Request $request, Product $product)
    {
        $this->assertProductInActiveBusiness($product);
        $data = $request->validate($this->rules());

        $batch = $product->batches()->create([
            ...$data,
            'received_at' => now(),
        ]);

        // Add the batch quantity onto the product's aggregate stock.
        if ((int) $data['quantity'] > 0) {
            $product->adjustStock((int) $data['quantity'], 'restock', 'Batch received '.($data['batch_number'] ?? ''), $request->user()->id, $request->user()->branch_id);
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

        $oldQty = (int) $batch->quantity;
        $batch->update($data);
        $newQty = (int) $batch->quantity;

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
        $qty = (int) $batch->quantity;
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

    private function rules(): array
    {
        return [
            'batch_number' => 'nullable|string|max:64',
            'expiry_date' => 'nullable|date',
            'cost_price' => 'nullable|numeric|min:0',
            'quantity' => 'required|integer|min:0',
        ];
    }
}
