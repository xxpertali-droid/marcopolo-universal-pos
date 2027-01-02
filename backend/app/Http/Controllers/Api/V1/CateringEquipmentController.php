<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringEquipment;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Catering equipment fleet (deg, crockery, tents, chairs…).
 *
 * The fleet is a catering-vertical asset: it is tagged with `business_type` so
 * the catering and hotel verticals (both enable `module:events`) each see only
 * their own fleet. Issues draw down `quantity`; the fleet is never deleted
 * while an issue is still outstanding.
 */
class CateringEquipmentController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 50), 1), 100);

        $paginator = CateringEquipment::when(Schema::hasColumn('catering_equipment', 'business_type'),
                fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->when($request->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$request->string('q').'%'))
            ->orderBy('name')
            ->paginate($per)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Catering equipment retrieved',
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

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'type' => ['nullable', Rule::in(CateringEquipment::TYPES)],
            'quantity' => 'nullable|integer|min:0',
            'unit' => 'nullable|string|max:20',
            'notes' => 'nullable|string|max:255',
            'is_active' => 'nullable|boolean',
        ]);

        $data['business_type'] = Setting::activeBusinessType();

        $equipment = CateringEquipment::create($data);

        return response()->json(['success' => true, 'message' => 'Equipment added', 'data' => $equipment], 201);
    }

    public function show(CateringEquipment $cateringEquipment)
    {
        $this->assertInActiveBusiness($cateringEquipment);

        return response()->json(['success' => true, 'data' => $cateringEquipment]);
    }

    public function update(Request $request, CateringEquipment $cateringEquipment)
    {
        $this->assertInActiveBusiness($cateringEquipment);

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:150',
            'type' => ['nullable', Rule::in(CateringEquipment::TYPES)],
            'quantity' => 'nullable|integer|min:0',
            'unit' => 'nullable|string|max:20',
            'notes' => 'nullable|string|max:255',
            'is_active' => 'nullable|boolean',
        ]);

        $cateringEquipment->update($data);

        return response()->json(['success' => true, 'message' => 'Equipment updated', 'data' => $cateringEquipment->fresh()]);
    }

    public function destroy(CateringEquipment $cateringEquipment)
    {
        $this->assertInActiveBusiness($cateringEquipment);

        // Block deletion while any issued unit is still unaccounted for —
        // silently cascade-deleting issues would lose missing/damaged history.
        $outstanding = $cateringEquipment->issues()
            ->whereRaw('quantity_returned + quantity_missing + quantity_damaged < quantity_issued')
            ->count();

        if ($outstanding > 0) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete equipment with items still issued.',
            ], 422);
        }

        $cateringEquipment->delete();

        return response()->json(['success' => true, 'message' => 'Equipment removed']);
    }
}
