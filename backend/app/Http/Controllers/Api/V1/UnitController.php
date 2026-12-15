<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\Unit;
use Illuminate\Http\Request;

class UnitController extends Controller
{
    /**
     * List units relevant to the ACTIVE business type. Strict, server-side
     * enforcement: only units tagged with the active type OR untagged (legacy /
     * global-seeded) units are returned, so one business never sees another
     * business's units. Mirrors ProductController's catalog scoping.
     */
    public function index(Request $request)
    {
        $units = Unit::withCount('products')
            ->where(Setting::activeBusinessScope())
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Units retrieved successfully',
            'data' => $units,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255|unique:units,name',
            'symbol' => 'nullable|string|max:16',
        ]);

        // A unit created under a business belongs to that business (per-vertical
        // isolation). The active type is assigned server-side — a client-supplied
        // business_type is never trusted here.
        $data['business_type'] = Setting::activeBusinessType();

        $unit = Unit::create($data);

        return response()->json([
            'success' => true,
            'message' => 'Unit created successfully',
            'data' => $unit,
        ], 201);
    }

    public function update(Request $request, Unit $unit)
    {
        $this->assertUnitInActiveBusiness($unit);

        $data = $request->validate([
            'name' => 'required|string|max:255|unique:units,name,'.$unit->id,
            'symbol' => 'nullable|string|max:16',
        ]);

        $unit->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Unit updated successfully',
            'data' => $unit->fresh(),
        ]);
    }

    public function destroy(Unit $unit)
    {
        $this->assertUnitInActiveBusiness($unit);

        if ($unit->products()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete a unit that still has products',
            ], 409);
        }

        $unit->delete();

        return response()->json([
            'success' => true,
            'message' => 'Unit deleted successfully',
        ]);
    }

    /**
     * Guard: a unit may only be modified while its owning business is active.
     * Untagged (legacy / global-seeded) units belong to every business.
     */
    private function assertUnitInActiveBusiness(Unit $unit): void
    {
        if ($unit->business_type !== null && $unit->business_type !== Setting::activeBusinessType()) {
            abort(403, 'This unit belongs to another business type.');
        }
    }
}
