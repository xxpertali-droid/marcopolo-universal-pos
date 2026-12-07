<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Register;
use Illuminate\Http\Request;

class RegisterController extends Controller
{
    /**
     * Physical registers. Cashiers read (to open a shift on one); only admins
     * manage them.
     */
    public function index(Request $request)
    {
        $query = Register::with('branch:id,name')
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->when($request->filled('active'), fn ($q) => $q->where('is_active', $request->boolean('active')))
            ->orderBy('name');

        return response()->json([
            'success' => true,
            'message' => 'Registers retrieved',
            'data' => $query->get()->map(fn (Register $r) => $this->present($r)),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'code' => 'nullable|string|max:50|unique:registers,code',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'is_active' => 'sometimes|boolean',
        ]);

        $register = Register::create([
            'name' => $data['name'],
            'code' => $data['code'] ?? null,
            'branch_id' => $data['branch_id'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Register created',
            'data' => $this->present($register->load('branch:id,name')),
        ], 201);
    }

    public function update(Request $request, Register $register)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:120',
            'code' => 'sometimes|nullable|string|max:50|unique:registers,code,'.$register->id,
            'branch_id' => 'sometimes|nullable|integer|exists:branches,id',
            'is_active' => 'sometimes|boolean',
        ]);

        $register->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Register updated',
            'data' => $this->present($register->fresh('branch:id,name')),
        ]);
    }

    /**
     * A register can only be deleted when it has no shifts; otherwise it is
     * deactivated so historical shifts keep their reference.
     */
    public function destroy(Register $register)
    {
        if ($register->sessions()->exists()) {
            $register->update(['is_active' => false]);

            return response()->json([
                'success' => true,
                'message' => 'Register deactivated (it has shifts).',
                'data' => $this->present($register->fresh('branch:id,name')),
            ]);
        }

        $register->delete();

        return response()->json([
            'success' => true,
            'message' => 'Register deleted',
        ]);
    }

    private function present(Register $r): array
    {
        return [
            'id' => $r->id,
            'name' => $r->name,
            'code' => $r->code,
            'branch_id' => $r->branch_id,
            'branch' => $r->relationLoaded('branch') ? $r->branch?->name : null,
            'is_active' => $r->is_active,
            'created_at' => $r->created_at,
        ];
    }
}
