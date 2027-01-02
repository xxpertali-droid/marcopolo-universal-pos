<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductVariantController extends Controller
{
    use GuardsBusinessType;

    /**
     * Variants for a product (both roles — read).
     */
    public function index(Product $product)
    {
        $this->assertProductInActiveBusiness($product);

        return response()->json([
            'success' => true,
            'message' => 'Variants retrieved',
            'data' => $product->variants()->orderBy('name')->get(),
        ]);
    }

    /**
     * Add a variant to a product (admin).
     */
    public function store(Request $request, Product $product)
    {
        $this->assertProductInActiveBusiness($product);

        $data = $request->validate($this->rules($product));

        $variant = $product->variants()->create($data);

        return response()->json([
            'success' => true,
            'message' => 'Variant added',
            'data' => $variant,
        ], 201);
    }

    /**
     * Update a variant (admin).
     */
    public function update(Request $request, ProductVariant $variant)
    {
        $this->assertProductInActiveBusiness($variant->product);
        $data = $request->validate($this->rules($variant->product, $variant->id));

        $oldStock = (int) $variant->stock_quantity;
        $variant->update($data);

        // Mirror the variant stock change onto the product's aggregate stock so
        // the global pool stays consistent (variant sales/edits never desync it).
        $newStock = (int) $variant->stock_quantity;
        if ($newStock !== $oldStock) {
            $product = $variant->product;
            $product->adjustStock(
                $newStock - $oldStock,
                $newStock > $oldStock ? 'restock' : 'adjustment',
                'Variant edit',
                $request->user()->id,
                $request->user()->branch_id
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Variant updated',
            'data' => $variant->fresh(),
        ]);
    }

    /**
     * Delete a variant (admin).
     */
    public function destroy(ProductVariant $variant)
    {
        $this->assertProductInActiveBusiness($variant->product);

        // Do not lose stock silently: remove the variant's stock from the
        // product's aggregate when it is deleted.
        $product = $variant->product;
        $variantStock = (int) $variant->stock_quantity;
        $variant->delete();
        if ($variantStock > 0 && $product) {
            $product->adjustStock(-$variantStock, 'adjustment', 'Variant removed', null, null);
        }

        return response()->json([
            'success' => true,
            'message' => 'Variant deleted',
        ]);
    }

    private function rules(Product $product, ?int $exceptId = null): array
    {
        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('product_variants', 'name')
                ->where(fn ($q) => $q->where('product_id', $product->id))
                ->ignore($exceptId)],
            'size' => 'nullable|string|max:20',
            'color' => 'nullable|string|max:40',
            'ram' => 'nullable|string|max:20',
            'storage' => 'nullable|string|max:20',
            'device_model_id' => 'nullable|integer|exists:device_models,id',
            'sku' => ['nullable', 'string', 'max:64', Rule::unique('product_variants', 'sku')
                ->where(fn ($q) => $q->where('product_id', $product->id))
                ->ignore($exceptId)],
            'barcode' => ['nullable', 'string', 'max:64', Rule::unique('product_variants', 'barcode')
                ->where(fn ($q) => $q->where('product_id', $product->id))
                ->ignore($exceptId)],
            'price' => 'nullable|numeric|min:0',
            'purchase_price' => 'nullable|numeric|min:0',
            'stock_quantity' => 'required|integer|min:0',
            'is_active' => 'sometimes|boolean',
        ];
    }
}
