<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\BakeryLabourRate;
use App\Models\BakeryOverhead;
use App\Models\BakerySubstitution;
use App\Models\Oven;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Bakery production configuration: ovens, ingredient substitutions, overhead
 * rates and labour rates. All rows are scoped to the active business type.
 */
class BakeryConfigController extends Controller
{
    use GuardsBusinessType;

    // ---- Ovens -------------------------------------------------------------

    public function ovens()
    {
        $rows = Oven::where('business_type', Setting::activeBusinessType())
            ->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'message' => 'Ovens retrieved',
            'data' => $rows->map(fn ($o) => $this->presentOven($o))->values(),
        ]);
    }

    public function storeOven(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'code' => 'nullable|string|max:40',
            'capacity_units_per_hour' => 'nullable|numeric|min:0',
            'max_tray_weight_kg' => 'nullable|numeric|min:0',
            'min_temp_c' => 'nullable|integer|min:0|max:1000',
            'max_temp_c' => 'nullable|integer|min:0|max:1000',
            'is_active' => 'nullable|boolean',
        ]);

        $oven = Oven::create(array_merge($data, [
            'business_type' => Setting::activeBusinessType(),
            'is_active' => $data['is_active'] ?? true,
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Oven created',
            'data' => $this->presentOven($oven),
        ], 201);
    }

    public function updateOven(Request $request, Oven $oven)
    {
        $this->assertInActiveBusiness($oven);

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:120',
            'code' => 'nullable|string|max:40',
            'capacity_units_per_hour' => 'nullable|numeric|min:0',
            'max_tray_weight_kg' => 'nullable|numeric|min:0',
            'min_temp_c' => 'nullable|integer|min:0|max:1000',
            'max_temp_c' => 'nullable|integer|min:0|max:1000',
            'is_active' => 'nullable|boolean',
        ]);

        $oven->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Oven updated',
            'data' => $this->presentOven($oven->fresh()),
        ]);
    }

    public function destroyOven(Oven $oven)
    {
        $this->assertInActiveBusiness($oven);
        $oven->delete();

        return response()->json(['success' => true, 'message' => 'Oven deleted']);
    }

    // ---- Substitutions -----------------------------------------------------

    public function substitutions()
    {
        $rows = BakerySubstitution::with('ingredient:id,name', 'substitute:id,name,purchase_price')
            ->where('business_type', Setting::activeBusinessType())
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Ingredient substitutions retrieved',
            'data' => $rows->map(fn ($s) => $this->presentSubstitution($s))->values(),
        ]);
    }

    public function storeSubstitution(Request $request)
    {
        $data = $request->validate([
            'ingredient_product_id' => 'required|integer|exists:products,id',
            'substitute_product_id' => 'required|integer|exists:products,id|different:ingredient_product_id',
            'conversion_ratio' => 'nullable|numeric|gt:0',
            'cost_impact_percent' => 'nullable|numeric',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:255',
        ]);

        $this->assertProductIdInActiveBusiness((int) $data['ingredient_product_id']);
        $this->assertProductIdInActiveBusiness((int) $data['substitute_product_id']);

        $sub = BakerySubstitution::create(array_merge($data, [
            'business_type' => Setting::activeBusinessType(),
            'conversion_ratio' => $data['conversion_ratio'] ?? 1,
            'cost_impact_percent' => $data['cost_impact_percent'] ?? 0,
            'is_active' => $data['is_active'] ?? true,
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Substitution created',
            'data' => $this->presentSubstitution($sub->load('ingredient:id,name', 'substitute:id,name,purchase_price')),
        ], 201);
    }

    public function destroySubstitution(BakerySubstitution $substitution)
    {
        $this->assertInActiveBusiness($substitution);
        $substitution->delete();

        return response()->json(['success' => true, 'message' => 'Substitution deleted']);
    }

    // ---- Overheads ---------------------------------------------------------

    public function overheads()
    {
        $rows = BakeryOverhead::where('business_type', Setting::activeBusinessType())->get();

        return response()->json([
            'success' => true,
            'message' => 'Overheads retrieved',
            'data' => $rows->map(fn ($o) => $this->presentOverhead($o))->values(),
        ]);
    }

    public function storeOverhead(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'amount_per_period' => 'nullable|numeric|min:0',
            'basis' => 'nullable|in:'.implode(',', BakeryOverhead::BASES),
            'per_unit_amount' => 'nullable|numeric|min:0',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:500',
        ]);

        $overhead = BakeryOverhead::create(array_merge($data, [
            'business_type' => Setting::activeBusinessType(),
            'basis' => $data['basis'] ?? 'per_unit',
            'is_active' => $data['is_active'] ?? true,
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Overhead created',
            'data' => $this->presentOverhead($overhead),
        ], 201);
    }

    public function destroyOverhead(BakeryOverhead $overhead)
    {
        $this->assertInActiveBusiness($overhead);
        $overhead->delete();

        return response()->json(['success' => true, 'message' => 'Overhead deleted']);
    }

    // ---- Labour rates ------------------------------------------------------

    public function labourRates()
    {
        $rows = BakeryLabourRate::where('business_type', Setting::activeBusinessType())->get();

        return response()->json([
            'success' => true,
            'message' => 'Labour rates retrieved',
            'data' => $rows->map(fn ($r) => [
                'id' => $r->id,
                'name' => $r->name,
                'hourly_rate' => (float) $r->hourly_rate,
                'is_active' => (bool) $r->is_active,
            ])->values(),
        ]);
    }

    public function storeLabourRate(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'hourly_rate' => 'required|numeric|min:0',
            'is_active' => 'nullable|boolean',
        ]);

        $rate = BakeryLabourRate::create(array_merge($data, [
            'business_type' => Setting::activeBusinessType(),
            'is_active' => $data['is_active'] ?? true,
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Labour rate created',
            'data' => [
                'id' => $rate->id,
                'name' => $rate->name,
                'hourly_rate' => (float) $rate->hourly_rate,
                'is_active' => (bool) $rate->is_active,
            ],
        ], 201);
    }

    public function destroyLabourRate(BakeryLabourRate $labourRate)
    {
        $this->assertInActiveBusiness($labourRate);
        $labourRate->delete();

        return response()->json(['success' => true, 'message' => 'Labour rate deleted']);
    }

    // ---- Presentation ------------------------------------------------------

    private function presentOven(Oven $o): array
    {
        return [
            'id' => $o->id,
            'name' => $o->name,
            'code' => $o->code,
            'capacity_units_per_hour' => (float) $o->capacity_units_per_hour,
            'max_tray_weight_kg' => $o->max_tray_weight_kg !== null ? (float) $o->max_tray_weight_kg : null,
            'min_temp_c' => $o->min_temp_c,
            'max_temp_c' => $o->max_temp_c,
            'is_active' => (bool) $o->is_active,
        ];
    }

    private function presentSubstitution(BakerySubstitution $s): array
    {
        return [
            'id' => $s->id,
            'ingredient_product_id' => $s->ingredient_product_id,
            'ingredient_name' => $s->ingredient?->name,
            'substitute_product_id' => $s->substitute_product_id,
            'substitute_name' => $s->substitute?->name,
            'conversion_ratio' => (float) $s->conversion_ratio,
            'cost_impact_percent' => (float) $s->cost_impact_percent,
            'is_active' => (bool) $s->is_active,
            'notes' => $s->notes,
        ];
    }

    private function presentOverhead(BakeryOverhead $o): array
    {
        return [
            'id' => $o->id,
            'name' => $o->name,
            'amount_per_period' => (float) $o->amount_per_period,
            'basis' => $o->basis,
            'per_unit_amount' => (float) $o->per_unit_amount,
            'is_active' => (bool) $o->is_active,
            'notes' => $o->notes,
        ];
    }
}
