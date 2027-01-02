<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\Doctor;
use App\Models\Prescription;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class PrescriptionController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;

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
            'patient_id' => 'nullable|integer|exists:patients,id',
            'patient_age' => 'nullable|integer|min:0|max:150',
            'doctor_name' => 'nullable|string|max:150',
            'doctor_id' => 'nullable|exists:doctors,id',
            'status' => 'nullable|in:dispensed,partial,awaiting',
            'issued_date' => 'nullable|date',
            'valid_until' => 'nullable|date',
            'refills_authorized' => 'nullable|integer|min:0|max:12',
            'is_repeat_allowed' => 'nullable|boolean',
            'note' => 'nullable|string|max:2000',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'nullable|numeric|min:0',
            'dosage_records' => 'nullable|array',
            'dosage_records.*.product_id' => 'nullable|integer|exists:products,id',
            'dosage_records.*.medicine_name' => 'nullable|string|max:255',
            'dosage_records.*.dosage' => 'nullable|string|max:120',
            'dosage_records.*.frequency' => 'nullable|string|max:120',
            'dosage_records.*.duration' => 'nullable|string|max:120',
            'dosage_records.*.route' => 'nullable|string|max:64',
            'dosage_records.*.timing' => 'nullable|string|max:120',
            'dosage_records.*.instructions' => 'nullable|string|max:2000',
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

        if (! empty($data['patient_id']) && ! $this->patientBelongsToActiveBusiness($data['patient_id'])) {
            return response()->json([
                'success' => false,
                'message' => 'This patient belongs to another business type.',
            ], 422);
        }

        $prescription = Prescription::create([
            'patient_name' => $data['patient_name'],
            'patient_phone' => $data['patient_phone'] ?? null,
            'patient_id' => $data['patient_id'] ?? null,
            'patient_age' => $data['patient_age'] ?? null,
            'doctor_name' => $this->resolveDoctorName($data),
            'doctor_id' => $data['doctor_id'] ?? null,
            'note' => $data['note'] ?? null,
            'issued_date' => $data['issued_date'] ?? now()->toDateString(),
            'valid_until' => $data['valid_until'] ?? null,
            'refills_authorized' => $data['refills_authorized'] ?? 0,
            'is_repeat_allowed' => (bool) ($data['is_repeat_allowed'] ?? false),
            'items' => $normalized,
            'total' => $total,
            'user_id' => $request->user()->id,
            'status' => $data['status'] ?? 'dispensed',
            'business_type' => \App\Models\Setting::activeBusinessType(),
        ]);

        $this->saveDosageRecordsInternal($prescription, $data['dosage_records'] ?? []);

        return response()->json([
            'success' => true,
            'message' => 'Prescription created successfully',
            'data' => $this->present($prescription->load('user:id,name', 'dosageRecords')),
        ], 201);
    }

    public function update(Request $request, Prescription $prescription)
    {
        $this->assertPrescriptionInActiveBusiness($prescription);

        $data = $request->validate([
            'patient_name' => 'required|string|max:150',
            'patient_phone' => 'nullable|string|max:40',
            'patient_id' => 'nullable|integer|exists:patients,id',
            'patient_age' => 'nullable|integer|min:0|max:150',
            'doctor_name' => 'nullable|string|max:150',
            'doctor_id' => 'nullable|exists:doctors,id',
            'status' => 'nullable|in:dispensed,partial,awaiting',
            'issued_date' => 'nullable|date',
            'valid_until' => 'nullable|date',
            'refills_authorized' => 'nullable|integer|min:0|max:12',
            'is_repeat_allowed' => 'nullable|boolean',
            'note' => 'nullable|string|max:2000',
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

        if (! empty($data['patient_id']) && ! $this->patientBelongsToActiveBusiness($data['patient_id'])) {
            return response()->json([
                'success' => false,
                'message' => 'This patient belongs to another business type.',
            ], 422);
        }

        $prescription->update([
            'patient_name' => $data['patient_name'],
            'patient_phone' => $data['patient_phone'] ?? null,
            'patient_id' => $data['patient_id'] ?? $prescription->patient_id,
            'patient_age' => $data['patient_age'] ?? $prescription->patient_age,
            'doctor_name' => $this->resolveDoctorName($data),
            'doctor_id' => $data['doctor_id'] ?? null,
            'note' => $data['note'] ?? $prescription->note,
            'issued_date' => $data['issued_date'] ?? $prescription->issued_date,
            'valid_until' => $data['valid_until'] ?? $prescription->valid_until,
            'refills_authorized' => $data['refills_authorized'] ?? $prescription->refills_authorized,
            'is_repeat_allowed' => $data['is_repeat_allowed'] ?? $prescription->is_repeat_allowed,
            'items' => $normalized,
            'total' => $total,
            'status' => $data['status'] ?? 'dispensed',
            'business_type' => \App\Models\Setting::activeBusinessType(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Prescription updated successfully',
            'data' => $this->present($prescription->fresh()->load('user:id,name', 'dosageRecords')),
        ]);
    }

    /**
     * Upload an attachment (scanned paper prescription / clinical note).
     * Sensitive content — the file is stored privately on the local disk and
     * served only through the authenticated download endpoint.
     */
    public function uploadAttachment(Request $request, Prescription $prescription)
    {
        $this->assertPrescriptionInActiveBusiness($prescription);

        $request->validate([
            'attachment' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:5120',
        ]);

        if ($prescription->attachment_path) {
            \Storage::disk('local')->delete($prescription->attachment_path);
        }

        $file = $request->file('attachment');
        $path = $file->store('prescriptions/'.$prescription->id, 'local');

        $prescription->update([
            'attachment_path' => $path,
            'attachment_mime' => $file->getClientMimeType(),
            'attachment_name' => $file->getClientOriginalName(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Prescription attachment uploaded',
            'data' => $this->present($prescription->fresh()->load('user:id,name', 'dosageRecords')),
        ]);
    }

    public function downloadAttachment(Prescription $prescription)
    {
        $this->assertPrescriptionInActiveBusiness($prescription);

        if (! $prescription->attachment_path || ! \Storage::disk('local')->exists($prescription->attachment_path)) {
            abort(404, 'No attachment for this prescription.');
        }

        return \Storage::disk('local')->download($prescription->attachment_path, $prescription->attachment_name ?: 'prescription');
    }

    /**
     * Authorise an (or another) repeat refill: set how many refills are allowed
     * and mark the prescription repeat-allowed. Admin/pharmacist action.
     */
    public function authorizeRefill(Request $request, Prescription $prescription)
    {
        $this->assertPrescriptionInActiveBusiness($prescription);

        $data = $request->validate([
            'refills_authorized' => 'required|integer|min:0|max:12',
            'valid_until' => 'nullable|date',
        ]);

        $prescription->update([
            'refills_authorized' => $data['refills_authorized'],
            'is_repeat_allowed' => $data['refills_authorized'] > 0,
            'valid_until' => $data['valid_until'] ?? $prescription->valid_until,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Refill authorisation updated',
            'data' => $this->present($prescription->fresh()->load('user:id,name', 'dosageRecords')),
        ]);
    }

    /**
     * Replace the structured dosage records for a prescription.
     */
    public function saveDosageRecords(Request $request, Prescription $prescription)
    {
        $this->assertPrescriptionInActiveBusiness($prescription);

        $data = $request->validate([
            'dosage_records' => 'required|array',
            'dosage_records.*.product_id' => 'nullable|integer|exists:products,id',
            'dosage_records.*.medicine_name' => 'nullable|string|max:255',
            'dosage_records.*.dosage' => 'nullable|string|max:120',
            'dosage_records.*.frequency' => 'nullable|string|max:120',
            'dosage_records.*.duration' => 'nullable|string|max:120',
            'dosage_records.*.route' => 'nullable|string|max:64',
            'dosage_records.*.timing' => 'nullable|string|max:120',
            'dosage_records.*.instructions' => 'nullable|string|max:2000',
        ]);

        $this->saveDosageRecordsInternal($prescription, $data['dosage_records']);

        return response()->json([
            'success' => true,
            'message' => 'Dosage records saved',
            'data' => $this->present($prescription->fresh()->load('user:id,name', 'dosageRecords')),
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
     * Bulk prescription actions (admin, module-gated), scoped to the active
     * business type. Prescriptions that already produced a POS order are
     * financial history and are skipped on delete.
     * Supported: delete, set-status, edit (status).
     */
    public function bulk(Request $request)
    {
        return $this->bulkAction($request, Prescription::query(), [
            'delete' => function (Collection $rows) {
                $deleted = 0;
                $skipped = [];
                foreach ($rows as $row) {
                    if ($row->pos_order_id) {
                        $skipped[] = $row->id;
                        continue;
                    }
                    $row->delete();
                    $deleted++;
                }

                return ['processed' => $deleted, 'skipped' => $skipped];
            },
            'set-status' => function (Collection $rows) use ($request) {
                $data = $request->validate(['status' => 'required|string|max:40']);
                $updated = 0;
                foreach ($rows as $row) {
                    $row->update(['status' => $data['status']]);
                    $updated++;
                }

                return ['processed' => $updated];
            },
            'edit' => fn (Collection $rows) => $this->bulkEditAction($request, $rows, [
                'status' => ['type' => 'string'],
            ]),
        ], 'prescriptions');
    }

    /**
     * Pharmacist verification workflow: mark a prescription verified (or
     * rejected, or reset to unverified). Records who verified it and when.
     * Admin-only (route gated role:admin). Verification is an auditable state;
     * it does not change the existing dispense flow.
     */
    public function verify(Request $request, Prescription $prescription)
    {
        $this->assertPrescriptionInActiveBusiness($prescription);

        $data = $request->validate([
            'verification_status' => 'required|in:verified,rejected,unverified',
        ]);

        $status = $data['verification_status'];
        $updates = ['verification_status' => $status];

        if ($status === 'unverified') {
            $updates['verified_at'] = null;
            $updates['verified_by'] = null;
        } else {
            $updates['verified_at'] = now();
            $updates['verified_by'] = $request->user()->id;
        }

        $prescription->update($updates);

        return response()->json([
            'success' => true,
            'message' => $status === 'verified'
                ? 'Prescription verified'
                : ($status === 'rejected' ? 'Prescription rejected' : 'Prescription reset to unverified'),
            'data' => $this->present($prescription->fresh()->load('user:id,name')),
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
            'patient_id' => $p->patient_id,
            'patient_age' => $p->patient_age,
            'doctor_name' => $p->doctor_name,
            'doctor_id' => $p->doctor_id,
            'note' => $p->note,
            'items' => $p->items,
            'total' => $p->total,
            'user_id' => $p->user_id,
            'status' => $p->status,
            'verification_status' => $p->verification_status ?? 'unverified',
            'verified_at' => $p->verified_at,
            'verified_by' => $p->verified_by,
            'pharmacist_id' => $p->pharmacist_id,
            'issued_date' => $p->issued_date?->toDateString(),
            'valid_until' => $p->valid_until?->toDateString(),
            'refills_authorized' => (int) $p->refills_authorized,
            'refills_used' => (int) $p->refills_used,
            'remaining_refills' => $p->remainingRefills(),
            'is_repeat_allowed' => (bool) $p->is_repeat_allowed,
            'can_repeat' => $p->canRepeat(),
            'has_attachment' => (bool) $p->attachment_path,
            'attachment_name' => $p->attachment_name,
            'dosage_records' => $p->relationLoaded('dosageRecords')
                ? $p->dosageRecords->map(fn ($d) => [
                    'id' => $d->id,
                    'product_id' => $d->product_id,
                    'medicine_name' => $d->medicine_name,
                    'dosage' => $d->dosage,
                    'frequency' => $d->frequency,
                    'duration' => $d->duration,
                    'route' => $d->route,
                    'timing' => $d->timing,
                    'instructions' => $d->instructions,
                ])->values()
                : [],
            'created_at' => $p->created_at,
            'updated_at' => $p->updated_at,
        ];
    }

    /**
     * A patient profile linked to a prescription must belong to the active
     * business (the same ownership rule as doctors/products).
     */
    private function patientBelongsToActiveBusiness(int $patientId): bool
    {
        $type = \App\Models\Patient::whereKey($patientId)->value('business_type');

        return $type === null || $type === \App\Models\Setting::activeBusinessType();
    }

    private function saveDosageRecordsInternal(Prescription $prescription, array $records): void
    {
        $prescription->dosageRecords()->delete();

        foreach ($records as $record) {
            $product = null;
            if (! empty($record['product_id'])) {
                $product = Product::find($record['product_id']);
                if (! $product || ! $this->belongsToActiveBusiness($product->business_type)) {
                    continue;
                }
            }

            $prescription->dosageRecords()->create([
                'product_id' => $product?->id,
                'medicine_name' => $record['medicine_name'] ?? $product?->name,
                'dosage' => $record['dosage'] ?? null,
                'frequency' => $record['frequency'] ?? null,
                'duration' => $record['duration'] ?? null,
                'route' => $record['route'] ?? null,
                'timing' => $record['timing'] ?? null,
                'instructions' => $record['instructions'] ?? null,
            ]);
        }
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
