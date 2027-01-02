<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Models\Setting;
use Illuminate\Http\Request;

/**
 * Pharmacy patient profiles.
 *
 * Patient records are SENSITIVE PII (phone, DOB, allergies, medical notes), so
 * access is deliberately restricted:
 *  - reads require an authenticated staff role (route is inside the
 *    `role:cashier` group) and are scoped to the active business type;
 *  - a non-admin may only see the fields needed at the counter — the full
 *    profile (allergies / medical notes / DOB) is returned to admin/manager
 *    roles only, so a cashier cannot exfiltrate clinical notes;
 *  - all mutations are admin/manager only (route-gated by the caller).
 *
 * The controller itself never trusts a client-supplied business_type: records
 * are always created under the active type and read through the active scope.
 */
class PatientController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $query = Patient::query()
            ->where(Setting::activeBusinessScope())
            ->when($request->filled('q'), function ($q) use ($request) {
                $s = trim($request->string('q'));
                $q->where(fn ($w) => $w
                    ->where('name', 'like', "%{$s}%")
                    ->orWhere('phone', 'like', "%{$s}%")
                    ->orWhere('email', 'like', "%{$s}%"));
            })
            ->latest();

        $paginator = $query->paginate($per)->withQueryString();

        $full = $this->canSeeSensitiveFields($request);

        return response()->json([
            'success' => true,
            'message' => 'Patients retrieved successfully',
            'data' => [
                'items' => collect($paginator->items())->map(fn (Patient $p) => $this->present($p, $full)),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    public function show(Request $request, Patient $patient)
    {
        $this->assertInActiveBusiness($patient);

        return response()->json([
            'success' => true,
            'message' => 'Patient retrieved successfully',
            'data' => $this->present($patient->load('prescriptions'), $this->canSeeSensitiveFields($request)),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validatePatient($request);
        $data['business_type'] = Setting::activeBusinessType();

        $patient = Patient::create($data);

        return response()->json([
            'success' => true,
            'message' => 'Patient created successfully',
            'data' => $this->present($patient, true),
        ], 201);
    }

    public function update(Request $request, Patient $patient)
    {
        $this->assertInActiveBusiness($patient);
        $data = $this->validatePatient($request, $patient->id);

        $patient->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Patient updated successfully',
            'data' => $this->present($patient->fresh(), true),
        ]);
    }

    public function destroy(Patient $patient)
    {
        $this->assertInActiveBusiness($patient);

        // Never orphan prescription history: detach the patient link instead.
        $patient->prescriptions()->update(['patient_id' => null]);
        $patient->delete();

        return response()->json([
            'success' => true,
            'message' => 'Patient deleted successfully',
        ]);
    }

    private function validatePatient(Request $request, ?int $exceptId = null): array
    {
        return $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:255',
            'dob' => 'nullable|date|before:today',
            'age' => 'nullable|integer|min:0|max:150',
            'gender' => 'nullable|string|max:16',
            'address' => 'nullable|string|max:1000',
            'allergies' => 'nullable|string|max:2000',
            'medical_notes' => 'nullable|string|max:5000',
            'blood_group' => 'nullable|string|max:8',
            'emergency_contact' => 'nullable|string|max:120',
        ]);
    }

    /**
     * Sensitive fields (allergies / clinical notes / DOB) are only returned to
     * admin / manager roles. A cashier sees the counter-relevant fields.
     */
    private function canSeeSensitiveFields(Request $request): bool
    {
        $role = $request->user()?->role;

        return in_array($role, ['admin', 'super_owner', 'manager'], true);
    }

    private function present(Patient $p, bool $full = false): array
    {
        $base = [
            'id' => $p->id,
            'name' => $p->name,
            'phone' => $p->phone,
            'email' => $p->email,
            'gender' => $p->gender,
            'age' => $p->age,
            'business_type' => $p->business_type,
            'created_at' => $p->created_at,
            'updated_at' => $p->updated_at,
        ];

        if ($full) {
            $base += [
                'dob' => $p->dob?->toDateString(),
                'address' => $p->address,
                'allergies' => $p->allergies,
                'medical_notes' => $p->medical_notes,
                'blood_group' => $p->blood_group,
                'emergency_contact' => $p->emergency_contact,
            ];
            if ($p->relationLoaded('prescriptions')) {
                $base['prescriptions'] = $p->prescriptions->map(fn ($rx) => [
                    'id' => $rx->id,
                    'doctor_name' => $rx->doctor_name,
                    'status' => $rx->status,
                    'verification_status' => $rx->verification_status,
                    'created_at' => $rx->created_at,
                ])->values();
            }
        }

        return $base;
    }
}
