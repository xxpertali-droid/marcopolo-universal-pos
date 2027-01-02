<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Wastage;
use App\Services\BakeryService;
use Illuminate\Http\Request;

class WastageController extends Controller
{
    use GuardsBusinessType;

    public function __construct(private BakeryService $bakery) {}

    /**
     * Wastage entries (optionally by date / reason).
     */
    public function index(Request $request)
    {
        $query = Wastage::with('product:id,name,sku,purchase_price')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())
                  ->orWhereNull('business_type');
            });

        if ($request->has('from')) {
            $query->whereDate('entry_date', '>=', $request->input('from'));
        }
        if ($request->has('to')) {
            $query->whereDate('entry_date', '<=', $request->input('to'));
        }
        if ($request->has('reason')) {
            $query->where('reason', $request->input('reason'));
        }

        $rows = $query->latest('entry_date')->limit(500)->get();

        return response()->json([
            'success' => true,
            'message' => 'Wastage entries retrieved',
            'data' => [
                'items' => $rows->map(fn ($w) => $this->present($w))->values(),
                'totals' => [
                    'quantity' => round($rows->sum('quantity'), 3),
                    'value' => round($rows->sum('value'), 2),
                ],
            ],
        ]);
    }

    /**
     * Record an end-of-day wastage write-off (deducts the stock).
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'quantity' => 'required|numeric|gt:0',
            'reason' => 'required|string|max:255',
            'spoilage_type' => 'nullable|in:spoilage,damaged,expired,trimming,theft,other',
            'batch_id' => 'nullable|integer|exists:product_batches,id',
            'entry_date' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
        ]);

        $product = Product::findOrFail($data['product_id']);
        $this->assertProductInActiveBusiness($product);

        $wastage = $this->bakery->recordWastage(
            $product,
            (float) $data['quantity'],
            $data['reason'],
            $data['entry_date'] ?? now()->toDateString(),
            (int) $request->user()->id,
            $request->user()->branch_id,
            $data['notes'] ?? null,
            $data['spoilage_type'] ?? null,
            $data['batch_id'] ?? null
        );

        return response()->json([
            'success' => true,
            'message' => 'Wastage recorded',
            'data' => $this->present($wastage->load('product:id,name,sku')),
        ], 201);
    }

    public function destroy(Wastage $wastage)
    {
        $this->assertInActiveBusiness($wastage);

        $wastage->delete();

        return response()->json([
            'success' => true,
            'message' => 'Wastage entry deleted',
        ]);
    }

    private function present(Wastage $w): array
    {
        return [
            'id' => $w->id,
            'product_id' => $w->product_id,
            'product' => $w->relationLoaded('product') && $w->product
                ? ['id' => $w->product->id, 'name' => $w->product->name, 'sku' => $w->product->sku]
                : null,
            'quantity' => $w->quantity,
            'reason' => $w->reason,
            'spoilage_type' => $w->spoilage_type,
            'batch_id' => $w->batch_id,
            'value' => $w->value,
            'entry_date' => $w->entry_date?->toDateString(),
            'notes' => $w->notes,
            'created_at' => $w->created_at,
        ];
    }
}
