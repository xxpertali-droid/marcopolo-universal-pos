<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Doctor;
use App\Models\Prescription;
use App\Models\Product;
use Illuminate\Http\Request;

class PrescriptionController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $paginator = Prescription::with('user:id,name')
            ->where(fn ($q) => $q->where('business_type', \App\Models\Setting::activeBusinessType())->orWhereNull('business_type'))
            ->latest()
            ->paginate($per)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Prescriptions retrieved successfully',
            'data' => [
                'items' => collect($paginator->items())->map(fn ($p) => $this->present($p)),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    public function show(Prescription $prescription)
    {
        $this->assertPrescriptionInActiveBusiness($prescription);

        return response()->json([
            'success' => true,
            'message' => 'Prescription retrieved successfully',
            'data' => $this->present($prescription->load('user:id,name')),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'patient_name' => 'required|string|max:150',
            'patient_phone' => 'nullable|string|max:40',
            'doctor_name' => 'nullable|string|max:150',
            'doctor_id' => 'nullable|exists:doctors,id',
            'status' => 'nullable|in:dispensed,partial,awaiting',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'nullable|numeric|min:0',
        ]);

        [$normalized, $total] = $this->normalizeItems($data['items']);

        // L3 (security-reviewer, 2026-12-15): a doctor tagged with another
        // business type can never be linked to this vertical's prescription.
        if (! empty($data['doctor_id']) && ! $this->doctorBelongsToActiveBusiness($data['doctor_id'])) {
            return response()->json([
                'success' => false,
                'message' => 'This doctor belongs to another business type.',
            ], 422);
        }

        $prescription = Prescription::create([
            'patient_name' => $data['patient_name'],
            'patient_phone' => $data['patient_phone'] ?? null,
            'doctor_name' => $this->resolveDoctorName($data),
            'doctor_id' => $data['doctor_id'] ?? null,
            'items' => $normalized,
            'total' => $total,
            'user_id' => $request->user()->id,
            'status' => $data['status'] ?? 'dispensed',
            'business_type' => \App\Models\Setting::activeBusinessType(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Prescription created successfully',
            'data' => $this->present($prescription->load('user:id,name')),
        ], 201);
    }

    public function update(Request $request, Prescription $prescription)
    {
        $this->assertPrescriptionInActiveBusiness($prescription);

        $data = $request->validate([
            'patient_name' => 'required|string|max:150',
            'patient_phone' => 'nullable|string|max:40',
            'doctor_name' => 'nullable|string|max:150',
            'doctor_id' => 'nullable|exists:doctors,id',
            'status' => 'nullable|in:dispensed,partial,awaiting',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'nullable|numeric|min:0',
        ]);

        [$normalized, $total] = $this->normalizeItems($data['items']);

        if (! empty($data['doctor_id']) && ! $this->doctorBelongsToActiveBusiness($data['doctor_id'])) {
            return response()->json([
                'success' => false,
                'message' => 'This doctor belongs to another business type.',
            ], 422);
        }

        $prescription->update([
            'patient_name' => $data['patient_name'],
            'patient_phone' => $data['patient_phone'] ?? null,
            'doctor_name' => $this->resolveDoctorName($data),
            'doctor_id' => $data['doctor_id'] ?? null,
            'items' => $normalized,
            'total' => $total,
            'status' => $data['status'] ?? 'dispensed',
            'business_type' => \App\Models\Setting::activeBusinessType(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Prescription updated successfully',
            'data' => $this->present($prescription->fresh()->load('user:id,name')),
        ]);
    }

    public function destroy(Prescription $prescription)
    {
        $this->assertPrescriptionInActiveBusiness($prescription);

        $prescription->delete();

        return response()->json([
            'success' => true,
            'message' => 'Prescription deleted successfully',
        ]);
    }

    /**
     * Compute line totals and the grand total server-side from the current
     * product selling price unless an explicit unit_price is supplied.
     *
     * @return array{0: array, 1: float}
     */
    private function normalizeItems(array $items): array
    {
        $normalized = [];
        $total = 0.0;

        foreach ($items as $item) {
            $product = Product::findOrFail($item['product_id']);
            // Ownership: a prescription can only reference the active business's products.
            $this->assertProductInActiveBusiness($product);
            $unit = isset($item['unit_price']) ? (float) $item['unit_price'] : (float) $product->selling_price;
            $line = round($unit * $item['quantity'], 2);
            $total += $line;
            $normalized[] = [
                'product_id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'quantity' => (int) $item['quantity'],
                'unit_price' => $unit,
                'line_total' => $line,
            ];
        }

        return [$normalized, round($total, 2)];
    }

    private function present(Prescription $p): array
    {
        return [
            'id' => $p->id,
            'patient_name' => $p->patient_name,
            'patient_phone' => $p->patient_phone,
            'doctor_name' => $p->doctor_name,
            'doctor_id' => $p->doctor_id,
            'items' => $p->items,
            'total' => $p->total,
            'user_id' => $p->user_id,
            'status' => $p->status,
            'created_at' => $p->created_at,
            'updated_at' => $p->updated_at,
        ];
    }

    /**
     * Resolve the free-text doctor name: prefer the linked doctor's name when a
     * doctor_id is supplied, otherwise keep the supplied name (backward compat).
     */
    private function resolveDoctorName(array $data): ?string
    {
        if (! empty($data['doctor_id'])) {
            $doctor = Doctor::find($data['doctor_id']);
            if ($doctor) {
                return $doctor->name;
            }
        }

        return $data['doctor_name'] ?? null;
    }
}
