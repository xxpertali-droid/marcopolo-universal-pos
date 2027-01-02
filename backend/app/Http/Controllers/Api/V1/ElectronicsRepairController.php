<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductSerial;
use App\Models\RepairJob;
use App\Models\RepairJobPart;
use App\Models\Setting;
use App\Models\Technician;
use App\Services\Electronics\DeviceLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Repair ticket workflow: inspection → estimate → customer approval →
 * technician assignment → spare parts → delivery → warranty on repairs.
 */
class ElectronicsRepairController extends Controller
{
    use GuardsBusinessType;

    public function __construct(private readonly DeviceLifecycleService $lifecycle)
    {
    }

    public function inspect(Request $request, RepairJob $repairJob)
    {
        $this->assertInActiveBusiness($repairJob);
        $data = $request->validate([
            'inspection_notes' => 'required|string|max:2000',
            'diagnosis_notes' => 'nullable|string|max:2000',
            'estimated_cost' => 'nullable|numeric|min:0',
        ]);

        $repairJob->update(array_merge($data, ['status' => RepairJob::DIAGNOSED]));

        return $this->respond($repairJob, 'Repair inspected');
    }

    public function estimate(Request $request, RepairJob $repairJob)
    {
        $this->assertInActiveBusiness($repairJob);
        $data = $request->validate([
            'estimated_cost' => 'required|numeric|min:0',
            'labour_charges' => 'nullable|numeric|min:0',
            'other_charges' => 'nullable|numeric|min:0',
            'inspection_notes' => 'nullable|string|max:2000',
        ]);

        $repairJob->update($data);
        $repairJob->recomputeBalance();

        return $this->respond($repairJob, 'Repair estimate updated');
    }

    /**
     * Record the customer's approval (or rejection) of the estimate.
     */
    public function approve(Request $request, RepairJob $repairJob)
    {
        $this->assertInActiveBusiness($repairJob);
        $data = $request->validate([
            'approval_status' => ['required', Rule::in(RepairJob::APPROVAL_STATUSES)],
            'note' => 'nullable|string|max:500',
        ]);

        $updates = ['approval_status' => $data['approval_status']];
        if ($data['approval_status'] === RepairJob::APPROVAL_APPROVED) {
            $updates['approved_at'] = now();
            $updates['status'] = RepairJob::DIAGNOSED;
        } elseif ($data['approval_status'] === RepairJob::APPROVAL_REJECTED) {
            $updates['status'] = RepairJob::CANCELLED;
        }

        $repairJob->update($updates);

        if ($repairJob->serial_id) {
            $serial = ProductSerial::find($repairJob->serial_id);
            if ($serial) {
                $this->lifecycle->record(
                    $serial,
                    'repair_approval',
                    'Customer '.$data['approval_status'].' repair '.$repairJob->job_number,
                    ['repair_job_id' => $repairJob->id, 'approval_status' => $data['approval_status']],
                    $request->user()?->id
                );
            }
        }

        return $this->respond($repairJob, 'Customer approval recorded');
    }

    /**
     * Assign a technician / service centre to the ticket.
     */
    public function assign(Request $request, RepairJob $repairJob)
    {
        $this->assertInActiveBusiness($repairJob);
        $data = $request->validate([
            'technician_id' => 'nullable|integer|exists:technicians,id',
            'service_center_id' => 'nullable|integer|exists:service_centers,id',
            'technician' => 'nullable|string|max:100',
        ]);

        $updates = [];
        if (! empty($data['technician_id'])) {
            $tech = Technician::find($data['technician_id']);
            $updates['technician_id'] = $tech->id;
            $updates['technician'] = $tech->name;
            if ($tech->service_center_id && empty($data['service_center_id'])) {
                $updates['service_center_id'] = $tech->service_center_id;
            }
        }
        if (! empty($data['service_center_id'])) {
            $updates['service_center_id'] = $data['service_center_id'];
        }
        if (! empty($data['technician'])) {
            $updates['technician'] = $data['technician'];
        }

        $repairJob->update($updates);

        return $this->respond($repairJob, 'Technician assigned');
    }

    /**
     * Deliver the repaired device and stamp the repair warranty window.
     */
    public function deliver(Request $request, RepairJob $repairJob)
    {
        $this->assertInActiveBusiness($repairJob);
        $data = $request->validate([
            'repair_warranty_days' => 'nullable|integer|min:0|max:3650',
            'delivery_notes' => 'nullable|string|max:1000',
        ]);

        $days = $data['repair_warranty_days'] ?? $repairJob->repair_warranty_days;
        $updates = [
            'status' => RepairJob::DELIVERED,
            'delivered_at' => now(),
        ];
        if ($days !== null) {
            $updates['repair_warranty_days'] = $days;
            $updates['warranty_end_date'] = now()->addDays((int) $days)->toDateString();
        }
        if (! empty($data['delivery_notes'])) {
            $updates['diagnosis_notes'] = trim(($repairJob->diagnosis_notes ?? '')."\n".$data['delivery_notes']);
        }

        $repairJob->update($updates);

        if ($repairJob->serial_id) {
            $serial = ProductSerial::find($repairJob->serial_id);
            if ($serial) {
                $this->lifecycle->record(
                    $serial,
                    'repair_delivered',
                    'Repair '.$repairJob->job_number.' delivered',
                    ['repair_job_id' => $repairJob->id, 'warranty_end_date' => $repairJob->warranty_end_date?->toDateString()],
                    $request->user()?->id
                );
            }
        }

        return $this->respond($repairJob, 'Repair delivered');
    }

    /**
     * Repair-parts inventory: products with stock that can be consumed by a
     * repair ticket (parts / accessories / components).
     */
    public function partsInventory(Request $request)
    {
        $query = Product::with('category:id,name')
            ->where('business_type', Setting::activeBusinessType())
            ->where('is_active', true);

        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                  ->orWhere('sku', 'like', "%{$term}%")
                  ->orWhere('barcode', 'like', "%{$term}%");
            });
        }
        if ($request->boolean('low_stock')) {
            $query->whereColumn('stock_quantity', '<=', 'low_stock_threshold');
        }

        return response()->json([
            'success' => true,
            'message' => 'Repair parts inventory retrieved',
            'data' => $query->orderBy('name')->limit(300)->get()->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'barcode' => $p->barcode,
                'category' => $p->category?->name,
                'stock_quantity' => (float) $p->stock_quantity,
                'purchase_price' => (float) $p->purchase_price,
                'selling_price' => (float) $p->selling_price,
                'low_stock_threshold' => $p->low_stock_threshold,
            ])->values(),
        ]);
    }

    /**
     * Parts consumed by a single repair ticket.
     */
    public function parts(Request $request, RepairJob $repairJob)
    {
        $this->assertInActiveBusiness($repairJob);

        return response()->json([
            'success' => true,
            'message' => 'Repair parts retrieved',
            'data' => $repairJob->parts()->with('product:id,name,sku')->get(),
        ]);
    }

    /**
     * Attach a repair part, consuming its stock when it references a product.
     */
    public function addPart(Request $request, RepairJob $repairJob)
    {
        $this->assertInActiveBusiness($repairJob);
        $data = $request->validate([
            'part_name' => 'required|string|max:150',
            'quantity' => 'nullable|numeric|min:0.01',
            'unit_price' => 'nullable|numeric|min:0',
            'product_id' => 'nullable|integer|exists:products,id',
        ]);

        $qty = (float) ($data['quantity'] ?? 1);
        $price = (float) ($data['unit_price'] ?? 0);

        if (! empty($data['product_id'])) {
            $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($data, $qty, $price, $repairJob, $request) {
            $part = $repairJob->parts()->create([
                'product_id' => $data['product_id'] ?? null,
                'part_name' => $data['part_name'],
                'quantity' => $qty,
                'unit_price' => $price,
                'total' => round($qty * $price, 2),
            ]);

            if (! empty($data['product_id'])) {
                $product = Product::find($data['product_id']);
                if ($product && $product->tracksStock()) {
                    $product->adjustStock(-$qty, 'adjustment', 'Repair part for '.$repairJob->job_number, $request->user()?->id, $request->user()?->branch_id);
                }
            }

            $repairJob->recomputeBalance();
        });

        return $this->respond($repairJob->fresh('parts'), 'Repair part added', 201);
    }

    /**
     * Remove a repair part and restore its stock when it referenced a product.
     */
    public function removePart(Request $request, RepairJob $repairJob, RepairJobPart $part)
    {
        $this->assertInActiveBusiness($repairJob);

        \Illuminate\Support\Facades\DB::transaction(function () use ($part, $repairJob, $request) {
            if ($part->product_id) {
                $product = Product::find($part->product_id);
                if ($product && $product->tracksStock()) {
                    $product->adjustStock((float) $part->quantity, 'adjustment', 'Repair part returned from '.$repairJob->job_number, $request->user()?->id, $request->user()?->branch_id);
                }
            }
            $part->delete();
            $repairJob->recomputeBalance();
        });

        return $this->respond($repairJob->fresh('parts'), 'Repair part removed');
    }

    private function respond(RepairJob $repairJob, string $message, int $status = 200)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => [
                'id' => $repairJob->id,
                'job_number' => $repairJob->job_number,
                'status' => $repairJob->status,
                'approval_status' => $repairJob->approval_status,
                'approved_at' => $repairJob->approved_at?->toDateTimeString(),
                'delivered_at' => $repairJob->delivered_at?->toDateTimeString(),
                'technician' => $repairJob->technician,
                'technician_id' => $repairJob->technician_id,
                'service_center_id' => $repairJob->service_center_id,
                'inspection_notes' => $repairJob->inspection_notes,
                'diagnosis_notes' => $repairJob->diagnosis_notes,
                'estimated_cost' => $repairJob->estimated_cost !== null ? (float) $repairJob->estimated_cost : null,
                'parts_cost' => (float) $repairJob->parts_cost,
                'labour_charges' => (float) $repairJob->labour_charges,
                'other_charges' => (float) $repairJob->other_charges,
                'advance_paid' => (float) $repairJob->advance_paid,
                'balance_due' => (float) $repairJob->balance_due,
                'repair_warranty_days' => $repairJob->repair_warranty_days,
                'warranty_end_date' => $repairJob->warranty_end_date?->toDateString(),
                'parts' => $repairJob->relationLoaded('parts') ? $repairJob->parts->map(fn ($p) => [
                    'id' => $p->id, 'part_name' => $p->part_name, 'quantity' => $p->quantity,
                    'unit_price' => $p->unit_price, 'total' => $p->total,
                ])->values() : [],
            ],
        ], $status);
    }
}
