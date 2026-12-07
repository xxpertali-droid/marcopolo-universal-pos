<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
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
            'status' => 'nullable|in:dispensed,partial,awaiting',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'nullable|numeric|min:0',
        ]);

        [$normalized, $total] = $this->normalizeItems($data['items']);

        $prescription = Prescription::create([
            'patient_name' => $data['patient_name'],
            'patient_phone' => $data['patient_phone'] ?? null,
            'doctor_name' => $data['doctor_name'] ?? null,
            'items' => $normalized,
            'total' => $total,
            'user_id' => $request->user()->id,
            'status' => $data['status'] ?? 'dispensed',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Prescription created successfully',
            'data' => $this->present($prescription->load('user:id,name')),
        ], 201);
    }

    public function update(Request $request, Prescription $prescription)
    {
        $data = $request->validate([
            'patient_name' => 'required|string|max:150',
            'patient_phone' => 'nullable|string|max:40',
            'doctor_name' => 'nullable|string|max:150',
            'status' => 'nullable|in:dispensed,partial,awaiting',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unit_price' => 'nullable|numeric|min:0',
        ]);

        [$normalized, $total] = $this->normalizeItems($data['items']);

        $prescription->update([
            'patient_name' => $data['patient_name'],
            'patient_phone' => $data['patient_phone'] ?? null,
            'doctor_name' => $data['doctor_name'] ?? null,
            'items' => $normalized,
            'total' => $total,
            'status' => $data['status'] ?? 'dispensed',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Prescription updated successfully',
            'data' => $this->present($prescription->fresh()->load('user:id,name')),
        ]);
    }

    public function destroy(Prescription $prescription)
    {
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
            'items' => $p->items,
            'total' => $p->total,
            'user_id' => $p->user_id,
            'status' => $p->status,
            'created_at' => $p->created_at,
            'updated_at' => $p->updated_at,
        ];
    }
}
