<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Doctor;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Doctor directory for the Medical / Pharmacy vertical.
 *
 * A doctor is linked to prescriptions (doctor_id) and carries professional
 * registration details used by the controlled-drug / prescription audit trail.
 * Fully business-scoped: a doctor created under one vertical is never visible
 * or mutable under another.
 */
class DoctorController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);
        $q = Doctor::activeBusiness()
            ->when($request->filled('search'), function ($query) use ($request) {
                $s = trim($request->input('search'));
                $query->where(fn ($q) => $q
                    ->where('name', 'like', "%{$s}%")
                    ->orWhere('registration_no', 'like', "%{$s}%")
                    ->orWhere('specialization', 'like', "%{$s}%"));
            })
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->input('status')))
            ->latest();

        $paginator = $q->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Doctors retrieved successfully',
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

    public function show(Doctor $doctor)
    {
        $this->assertInActiveBusiness($doctor);

        return response()->json([
            'success' => true,
            'message' => 'Doctor retrieved successfully',
            'data' => $doctor->loadCount('prescriptions'),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateDoctor($request);
        $data['business_type'] = Setting::activeBusinessType();

        $doctor = Doctor::create($data);

        return response()->json([
            'success' => true,
            'message' => 'Doctor created successfully',
            'data' => $doctor,
        ], 201);
    }

    public function update(Request $request, Doctor $doctor)
    {
        $this->assertInActiveBusiness($doctor);
        $data = $this->validateDoctor($request, $doctor->id);

        $doctor->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Doctor updated successfully',
            'data' => $doctor->fresh(),
        ]);
    }

    public function destroy(Doctor $doctor)
    {
        $this->assertInActiveBusiness($doctor);

        // Do not orphan prescriptions: detach the doctor link instead of failing.
        $doctor->prescriptions()->update(['doctor_id' => null]);
        $doctor->delete();

        return response()->json([
            'success' => true,
            'message' => 'Doctor deleted successfully',
        ]);
    }

    private function validateDoctor(Request $request, ?int $exceptId = null): array
    {
        return $request->validate([
            'name' => 'required|string|max:255',
            'registration_no' => ['nullable', 'string', 'max:64', Rule::unique('doctors', 'registration_no')->ignore($exceptId)],
            'specialization' => 'nullable|string|max:255',
            'hospital' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:32',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string|max:1000',
            'status' => 'nullable|string|in:active,inactive',
        ]);
    }
}
