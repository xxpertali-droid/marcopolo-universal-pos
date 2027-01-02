<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CustomerGroup;
use Illuminate\Http\Request;

class CustomerGroupController extends Controller
{
    /**
     * Customer groups (list for dropdowns + management). Cashiers read.
     */
    public function index(Request $request)
    {
        $query = CustomerGroup::withCount('customers')->orderBy('name');

        if (! $request->user()->isAdmin()) {
            $query->where('is_active', true);
        }

        return response()->json([
            'success' => true,
            'message' => 'Customer groups retrieved',
            'data' => $query->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'code' => 'required|string|max:50|unique:customer_groups,code',
            'discount_percent' => 'nullable|numeric|min:0|max:100',
            'loyalty_multiplier' => 'nullable|numeric|min:0|max:10',
            'tier_min_spend' => 'nullable|numeric|min:0',
            'credit_limit' => 'nullable|numeric|min:0',
            'is_active' => 'sometimes|boolean',
        ]);

        $group = CustomerGroup::create([
            'name' => $data['name'],
            'code' => strtolower(trim($data['code'])),
            'discount_percent' => $data['discount_percent'] ?? 0,
            'loyalty_multiplier' => $data['loyalty_multiplier'] ?? 1,
            'tier_min_spend' => $data['tier_min_spend'] ?? null,
            'credit_limit' => $data['credit_limit'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json(['success' => true, 'message' => 'Customer group created', 'data' => $group], 201);
    }

    public function update(Request $request, CustomerGroup $customerGroup)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:120',
            'code' => 'sometimes|string|max:50|unique:customer_groups,code,'.$customerGroup->id,
            'discount_percent' => 'sometimes|numeric|min:0|max:100',
            'loyalty_multiplier' => 'sometimes|numeric|min:0|max:10',
            'tier_min_spend' => 'sometimes|nullable|numeric|min:0',
            'credit_limit' => 'sometimes|nullable|numeric|min:0',
            'is_active' => 'sometimes|boolean',
        ]);

        $customerGroup->update($data);

        return response()->json(['success' => true, 'message' => 'Customer group updated', 'data' => $customerGroup->fresh()]);
    }

    /**
     * A group with customers is deactivated rather than deleted.
     */
    public function destroy(CustomerGroup $customerGroup)
    {
        if ($customerGroup->customers()->exists()) {
            $customerGroup->update(['is_active' => false]);

            return response()->json([
                'success' => true,
                'message' => 'Customer group deactivated (it has members).',
                'data' => $customerGroup->fresh(),
            ]);
        }

        $customerGroup->delete();

        return response()->json(['success' => true, 'message' => 'Customer group deleted']);
    }
}
