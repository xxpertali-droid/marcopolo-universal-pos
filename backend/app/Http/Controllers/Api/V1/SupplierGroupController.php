<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SupplierGroup;
use Illuminate\Http\Request;

class SupplierGroupController extends Controller
{
    public function index(Request $request)
    {
        $query = SupplierGroup::withCount('suppliers')->orderBy('name');

        if ($request->user()->role !== 'admin') {
            $query->where('is_active', true);
        }

        return response()->json([
            'success' => true,
            'message' => 'Supplier groups retrieved',
            'data' => $query->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'code' => 'required|string|max:50|unique:supplier_groups,code',
            'is_active' => 'sometimes|boolean',
        ]);

        $group = SupplierGroup::create([
            'name' => $data['name'],
            'code' => strtolower(trim($data['code'])),
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json(['success' => true, 'message' => 'Supplier group created', 'data' => $group], 201);
    }

    public function update(Request $request, SupplierGroup $supplierGroup)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:120',
            'code' => 'sometimes|string|max:50|unique:supplier_groups,code,'.$supplierGroup->id,
            'is_active' => 'sometimes|boolean',
        ]);

        $supplierGroup->update($data);

        return response()->json(['success' => true, 'message' => 'Supplier group updated', 'data' => $supplierGroup->fresh()]);
    }

    public function destroy(SupplierGroup $supplierGroup)
    {
        if ($supplierGroup->suppliers()->exists()) {
            $supplierGroup->update(['is_active' => false]);

            return response()->json([
                'success' => true,
                'message' => 'Supplier group deactivated (it has members).',
                'data' => $supplierGroup->fresh(),
            ]);
        }

        $supplierGroup->delete();

        return response()->json(['success' => true, 'message' => 'Supplier group deleted']);
    }
}
