<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Setting;
use App\Models\TradeIn;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Trade-in / buyback support: old-device evaluation, condition-based valuation,
 * buyback records and the trade-in history.
 */
class ElectronicsTradeInController extends Controller
{
    use GuardsBusinessType;

    /**
     * Evaluate an old device and return a suggested trade value (not persisted).
     */
    public function evaluate(Request $request)
    {
        $data = $request->validate([
            'old_product_id' => 'nullable|integer|exists:products,id',
            'old_product_name' => 'nullable|string|max:150',
            'device_condition' => ['required', Rule::in(TradeIn::CONDITIONS)],
            'age_months' => 'nullable|integer|min:0|max:240',
            'base_price' => 'nullable|numeric|min:0',
        ]);

        $base = $data['base_price'] ?? null;
        if ($base === null && ! empty($data['old_product_id'])) {
            $this->assertProductIdInActiveBusiness((int) $data['old_product_id']);
            $product = Product::find($data['old_product_id']);
            $base = $product ? (float) $product->selling_price : 0;
        }
        $base = (float) ($base ?? 0);

        $factors = [
            'new' => 0.85,
            'like_new' => 0.75,
            'good' => 0.60,
            'fair' => 0.45,
            'poor' => 0.30,
        ];
        $factor = $factors[$data['device_condition']] ?? 0.5;
        $ageMonths = (int) ($data['age_months'] ?? 0);
        $ageFactor = max(0.35, 1 - ($ageMonths * 0.012));
        $suggested = round($base * $factor * $ageFactor, 2);

        return response()->json([
            'success' => true,
            'message' => 'Device evaluated',
            'data' => [
                'old_product_id' => $data['old_product_id'] ?? null,
                'old_product_name' => $data['old_product_name'] ?? null,
                'device_condition' => $data['device_condition'],
                'base_price' => $base,
                'age_months' => $ageMonths,
                'condition_factor' => $factor,
                'age_factor' => round($ageFactor, 4),
                'suggested_value' => $suggested,
                'min_value' => round($suggested * 0.85, 2),
                'max_value' => round($suggested * 1.15, 2),
            ],
        ]);
    }

    public function buybacks(Request $request)
    {
        $query = TradeIn::with('customer:id,name,phone', 'oldProduct:id,name')
            ->where('mode', TradeIn::BUYBACK)
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            });

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('trade_number', 'like', "%{$term}%")
                  ->orWhere('customer_name', 'like', "%{$term}%")
                  ->orWhere('old_serial_number', 'like', "%{$term}%");
            });
        }

        return response()->json([
            'success' => true,
            'message' => 'Buybacks retrieved',
            'data' => $query->latest()->limit(300)->get()->map(fn ($t) => [
                'id' => $t->id,
                'trade_number' => $t->trade_number,
                'customer_name' => $t->customer_name,
                'customer_phone' => $t->customer_phone,
                'old_product_name' => $t->old_product_name,
                'old_serial_number' => $t->old_serial_number,
                'device_condition' => $t->device_condition,
                'trade_value' => (float) $t->trade_value,
                'cost_value' => $t->cost_value !== null ? (float) $t->cost_value : null,
                'used_serial_id' => $t->used_serial_id,
                'status' => $t->status,
                'created_at' => $t->created_at,
            ])->values(),
        ]);
    }

    /**
     * Trade-in valuation summary (condition mix + value totals).
     */
    public function valuationSummary(Request $request)
    {
        $rows = TradeIn::where(function ($q) {
            $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
        })->where('status', TradeIn::COMPLETED)->get();

        $byCondition = $rows->groupBy(fn ($t) => $t->device_condition ?: 'unspecified')->map(fn ($g) => [
            'count' => $g->count(),
            'total_value' => round($g->sum('trade_value'), 2),
        ])->values();

        $byMode = $rows->groupBy('mode')->map(fn ($g) => [
            'count' => $g->count(),
            'total_value' => round($g->sum('trade_value'), 2),
        ])->values();

        return response()->json([
            'success' => true,
            'message' => 'Trade-in valuation summary retrieved',
            'data' => [
                'total_trades' => $rows->count(),
                'total_value' => round($rows->sum('trade_value'), 2),
                'total_cost' => round($rows->sum(fn ($t) => (float) ($t->cost_value ?? $t->trade_value)), 2),
                'by_condition' => $byCondition,
                'by_mode' => $byMode,
            ],
        ]);
    }
}
