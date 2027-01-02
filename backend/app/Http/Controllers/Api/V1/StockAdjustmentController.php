<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockAdjustmentController extends Controller
{
    /**
     * Stock adjustment history, optionally filtered by product.
     */
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 15), 1), 100);

        $query = StockAdjustment::with(['product:id,name,sku', 'user:id,name'])
            // Strict business-type isolation: only history for the ACTIVE
            // business's products. Another business's adjustments never surface.
            // Untagged (legacy) products are treated as belonging (safe migration).
            ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->when($request->filled('product_id'), fn ($q) => $q->where('product_id', $request->integer('product_id')))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->string('type')))
            ->latest();

        $paginator = $query->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Stock adjustments retrieved',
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
     * Manual stock adjustment (in/out) with a reason.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'quantity_change' => 'required|numeric|not_in:0',
            'reason' => 'nullable|string|max:255',
            'type' => 'sometimes|in:adjustment,restock',
        ]);

        $product = Product::findOrFail($data['product_id']);

        // Ownership: a stock adjustment can only touch the active business's products.
        // Untagged (legacy) products are treated as belonging.
        if (! $this->belongsToActiveBusiness($product->business_type)) {
            return response()->json([
                'success' => false,
                'message' => 'This product belongs to another business type.',
            ], 403);
        }

        $change = round((float) $data['quantity_change'], 3);
        if ((float) $product->stock_quantity + $change < -0.000001) {
            return response()->json([
                'success' => false,
                'message' => 'Adjustment would make stock negative.',
            ], 422);
        }

        $before = (float) $product->stock_quantity;

        $product->adjustStock(
            $change,
            $data['type'] ?? ($change > 0 ? 'restock' : 'adjustment'),
            $data['reason'] ?? null,
            $request->user()->id,
            $request->user()->branch_id
        );

        // Alert admins when a MANUAL adjustment is unusually large (sales,
        // purchases and transfers go through adjustStock directly and are not
        // checked — those are normal business flows).
        \App\Services\StockAnomalyService::check(
            $product,
            $before,
            (float) $product->refresh()->stock_quantity,
            $data['type'] ?? ($change > 0 ? 'restock' : 'adjustment'),
            $data['reason'] ?? null,
            $request->user()->id,
        );

        return response()->json([
            'success' => true,
            'message' => 'Stock adjusted',
            'data' => [
                'product' => $product->fresh('category'),
                'adjustment' => $product->stockAdjustments()->latest()->first(),
            ],
        ], 201);
    }

    /**
     * Batch stock adjustment: ONE header document owning N line items (e.g. a
     * store stocktake). Each line adjusts a product's stock and records the
     * before/after so history is exact. Runs in a transaction — any invalid
     * line rolls the whole document back.
     */
    public function storeBatch(Request $request)
    {
        $data = $request->validate([
            'branch_id' => 'nullable|integer|exists:branches,id',
            'type' => 'required|in:adjustment,restock,stocktake,damage,refund',
            'reference' => 'nullable|string|max:120',
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity_change' => 'required|numeric|not_in:0',
            'items.*.reason' => 'nullable|string|max:255',
        ]);

        $products = Product::whereIn('id', collect($data['items'])->pluck('product_id'))
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($data['items'] as $line) {
            $product = $products->get($line['product_id']);
            if (! $product) {
                throw ValidationException::withMessages([
                    'items' => 'A selected product no longer exists.',
                ]);
            }
            if (! $this->belongsToActiveBusiness($product->business_type)) {
                throw ValidationException::withMessages([
                    'items' => "Product \"{$product->name}\" belongs to another business type.",
                ]);
            }
        }

        try {
            $adjustment = DB::transaction(function () use ($data, $products, $request) {
                $header = StockAdjustment::create([
                    'user_id' => $request->user()->id,
                    'branch_id' => $data['branch_id'] ?? $request->user()->branch_id,
                    'type' => $data['type'],
                    'reference' => $data['reference'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ]);

                foreach ($data['items'] as $line) {
                    $product = $products->get($line['product_id']);
                    $before = round((float) $product->stock_quantity, 3);
                    $change = round((float) $line['quantity_change'], 3);
                    $after = round($before + $change, 3);

                    if ($after < -0.000001) {
                        throw ValidationException::withMessages([
                            'items' => "Adjustment would make \"{$product->name}\" stock negative (only {$before} left).",
                        ]);
                    }

                    $product->adjustStock($change, $data['type'], $line['reason'] ?? $data['notes'] ?? null, $request->user()->id, $data['branch_id'] ?? $request->user()->branch_id);

                    // Same anomaly check as the single-line adjustment endpoint.
                    \App\Services\StockAnomalyService::check(
                        $product,
                        $before,
                        $after,
                        $data['type'],
                        $line['reason'] ?? $data['notes'] ?? null,
                        $request->user()->id,
                    );

                    StockAdjustmentItem::create([
                        'stock_adjustment_id' => $header->id,
                        'product_id' => $product->id,
                        'quantity_change' => $change,
                        'stock_before' => $before,
                        'stock_after' => $after,
                    ]);
                }

                return $header;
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
            'message' => 'Batch stock adjustment recorded',
            'data' => $adjustment->load('items.product:id,name,sku', 'user:id,name'),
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
}
