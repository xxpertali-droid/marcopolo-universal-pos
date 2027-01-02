<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\InstallmentPayment;
use App\Models\InstallmentPlan;
use App\Models\ProductSerial;
use App\Models\RepairJob;
use App\Models\RepairJobPart;
use App\Models\Setting;
use App\Models\TradeIn;
use App\Models\Warranty;
use App\Models\WarrantyClaim;
use App\Services\Electronics\DeviceLifecycleService;
use App\Services\Electronics\ImeiValidator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Electronics vertical.
 *
 *   - IMEI / serial tracking with full lifecycle history + duplicate block
 *   - warranties (period, lookup by serial/phone, claim, expiry report)
 *   - repair job cards (status flow, parts, labour, advance, delivery)
 *   - installment / EMI plans (schedule, payments, overdue reminders)
 *   - trade-in / exchange
 *   - serial-stock, warranty-expiry, installment and repair reports
 *
 * Module-gated by the `electronics` vertical (barcode/serials/variants flags)
 * so only the electronics vertical can reach these endpoints. Mutations are
 * admin-only (role:admin middleware at the route layer).
 */
class ElectronicsController extends Controller
{
    use GuardsBusinessType;

    // ---- Serials (IMEI) -----------------------------------------------------

    /**
     * List serials with stock-status and product context. Search by serial number
     * or product name; filter by status and product_id.
     */
    public function serials(Request $request)
    {
        $query = ProductSerial::with('product:id,name,sku', 'deviceModel:id,name,model_number', 'customer:id,name,phone')
            ->whereHas('product', Setting::activeBusinessScope());

        if ($request->has('status') && $request->input('status') !== '') {
            $query->where('status', $request->input('status'));
        }
        if ($request->has('condition') && $request->input('condition') !== '') {
            $query->where('condition', $request->input('condition'));
        }
        if ($request->has('product_id')) {
            $query->where('product_id', $request->input('product_id'));
        }
        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('serial_number', 'like', "%{$term}%")
                  ->orWhere('imei1', 'like', "%{$term}%")
                  ->orWhere('imei2', 'like', "%{$term}%")
                  ->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$term}%"));
            });
        }

        $rows = $query->latest()->paginate($request->integer('per_page', 50));

        return response()->json([
            'success' => true,
            'message' => 'Serials retrieved',
            'data' => [
                'items' => $rows->items(),
                'meta' => [
                    'current_page' => $rows->currentPage(),
                    'last_page' => $rows->lastPage(),
                    'total' => $rows->total(),
                    'per_page' => $rows->perPage(),
                ],
            ],
        ]);
    }

    /**
     * Register a serial/IMEI with an explicit duplicate block (serial_number is
     * unique at the DB level; we catch the collision and return a clean 422).
     */
    public function registerSerial(Request $request)
    {
        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'serial_number' => 'required|string|max:80',
            'imei1' => 'nullable|string|max:20',
            'imei2' => 'nullable|string|max:20',
            'device_model_id' => 'nullable|integer|exists:device_models,id',
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'purchase_id' => 'nullable|integer|exists:purchases,id',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'condition' => ['nullable', Rule::in(ProductSerial::CONDITIONS)],
            'grade' => 'nullable|string|max:10',
            'acquisition_type' => 'nullable|string|max:20',
            'cost_price' => 'nullable|numeric|min:0',
            'supplier_warranty_months' => 'nullable|integer|min:0|max:120',
            'supplier_warranty_end' => 'nullable|date',
            'notes' => 'nullable|string|max:2000',
            'status' => ['nullable', Rule::in([ProductSerial::IN_STOCK, ProductSerial::SOLD, ProductSerial::RETURNED])],
        ]);

        $this->assertProductIdInActiveBusiness((int) $data['product_id']);

        if (ProductSerial::where('serial_number', $data['serial_number'])->exists()) {
            throw ValidationException::withMessages([
                'serial_number' => 'This serial / IMEI number is already registered.',
            ]);
        }

        $imei1 = ImeiValidator::normalize($data['imei1'] ?? null);
        $imei2 = ImeiValidator::normalize($data['imei2'] ?? null);

        foreach (['imei1' => $imei1, 'imei2' => $imei2] as $field => $imei) {
            if ($imei === null) {
                continue;
            }
            if (! ImeiValidator::isValid($imei)) {
                throw ValidationException::withMessages([
                    $field => 'Invalid IMEI — a 15-digit number with a valid check digit is required.',
                ]);
            }
        }
        if ($imei1 !== null && $imei2 !== null && $imei1 === $imei2) {
            throw ValidationException::withMessages(['imei2' => 'IMEI 2 must differ from IMEI 1.']);
        }
        if ($imei1 !== null && ProductSerial::where('imei1', $imei1)->orWhere('imei2', $imei1)->exists()) {
            throw ValidationException::withMessages(['imei1' => 'This IMEI is already registered.']);
        }
        if ($imei2 !== null && ProductSerial::where('imei1', $imei2)->orWhere('imei2', $imei2)->exists()) {
            throw ValidationException::withMessages(['imei2' => 'This IMEI is already registered.']);
        }

        $serial = DB::transaction(function () use ($data, $imei1, $imei2, $request) {
            $serial = ProductSerial::create([
                'product_id' => $data['product_id'],
                'serial_number' => $data['serial_number'],
                'imei1' => $imei1,
                'imei2' => $imei2,
                'device_model_id' => $data['device_model_id'] ?? null,
                'supplier_id' => $data['supplier_id'] ?? null,
                'purchase_id' => $data['purchase_id'] ?? null,
                'customer_id' => $data['customer_id'] ?? null,
                'condition' => $data['condition'] ?? ProductSerial::CONDITION_NEW,
                'grade' => $data['grade'] ?? null,
                'acquisition_type' => $data['acquisition_type'] ?? 'purchase',
                'cost_price' => $data['cost_price'] ?? null,
                'supplier_warranty_months' => $data['supplier_warranty_months'] ?? null,
                'supplier_warranty_end' => $data['supplier_warranty_end'] ?? null,
                'notes' => $data['notes'] ?? null,
                'status' => $data['status'] ?? ProductSerial::IN_STOCK,
            ]);

            app(DeviceLifecycleService::class)->record(
                $serial,
                'registered',
                'Device registered'.($imei1 ? ' (IMEI '.$imei1.')' : ''),
                ['condition' => $serial->condition, 'acquisition_type' => $serial->acquisition_type],
                $request->user()?->id
            );

            return $serial;
        });

        return response()->json([
            'success' => true,
            'message' => 'Serial registered',
            'data' => $this->presentSerial($serial->load('product:id,name,sku', 'deviceModel:id,name', 'customer:id,name')),
        ], 201);
    }

    /**
     * Full lifecycle history of a single serial: its sale, repairs, warranty and
     * trade-in records, in reverse-chronological order.
     */
    public function serialHistory(ProductSerial $serial)
    {
        $this->assertProductInActiveBusiness($serial->product);

        $item = $serial->posOrderItem()->with('order:id,invoice_number,status,total,created_at')->first();
        $repairs = RepairJob::where('serial_id', $serial->id)
            ->select('id', 'job_number', 'status', 'parts_cost', 'labour_charges', 'created_at')
            ->orderByDesc('created_at')->get();
        $warranties = Warranty::where('serial_id', $serial->id)
            ->select('id', 'start_date', 'end_date', 'status', 'warranty_period_months', 'created_at')
            ->orderByDesc('created_at')->get();
        $tradeIns = TradeIn::where('old_serial_id', $serial->id)
            ->orWhere('new_serial_id', $serial->id)
            ->select('id', 'trade_number', 'mode', 'trade_value', 'status', 'created_at')
            ->orderByDesc('created_at')->get();
        $claims = WarrantyClaim::where('serial_id', $serial->id)
            ->select('id', 'claim_number', 'status', 'issue', 'claim_date', 'created_at')
            ->orderByDesc('created_at')->get();
        $events = $serial->events()
            ->select('id', 'event', 'description', 'metadata', 'user_id', 'created_at')
            ->orderByDesc('created_at')->limit(100)->get();

        return response()->json([
            'success' => true,
            'message' => 'Serial history retrieved',
            'data' => [
                'serial' => $this->presentSerial($serial->load('product:id,name,sku', 'deviceModel:id,name', 'customer:id,name')),
                'sale' => $item && $item->order ? [
                    'invoice_number' => $item->order->invoice_number,
                    'status' => $item->order->status,
                    'total' => $item->order->total,
                    'sold_at' => $item->order->created_at,
                ] : null,
                'repairs' => $repairs,
                'warranties' => $warranties,
                'trade_ins' => $tradeIns,
                'claims' => $claims,
                'events' => $events,
            ],
        ]);
    }

    // ---- Warranties ---------------------------------------------------------

    public function warranties(Request $request)
    {
        $query = Warranty::with('product:id,name,sku', 'customer:id,name,phone')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            });

        if ($request->has('status') && $request->input('status') !== '') {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('customer_name', 'like', "%{$term}%")
                  ->orWhere('customer_phone', 'like', "%{$term}%")
                  ->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$term}%"));
            });
        }

        return response()->json([
            'success' => true,
            'message' => 'Warranties retrieved',
            'data' => $query->latest()->limit(300)->get()->map(fn ($w) => $this->presentWarranty($w))->values(),
        ]);
    }

    public function storeWarranty(Request $request)
    {
        $data = $request->validate([
            'product_id' => 'nullable|integer|exists:products,id',
            'serial_id' => 'nullable|integer|exists:product_serials,id',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'warranty_period_months' => 'required|integer|min:1|max:120',
            'start_date' => 'required|date',
        ]);

        if (! empty($data['product_id'])) {
            $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        }

        $start = \Carbon\Carbon::parse($data['start_date']);
        $serial = ! empty($data['serial_id']) ? ProductSerial::find($data['serial_id']) : null;
        if ($serial) {
            $this->assertProductInActiveBusiness($serial->product);
        }

        $warranty = Warranty::create([
            'product_id' => $data['product_id'] ?? $serial?->product_id,
            'serial_id' => $data['serial_id'] ?? null,
            'customer_id' => $data['customer_id'] ?? null,
            'customer_name' => $data['customer_name'],
            'customer_phone' => $data['customer_phone'] ?? null,
            'warranty_period_months' => (int) $data['warranty_period_months'],
            'start_date' => $start->toDateString(),
            'end_date' => $start->copy()->addMonths((int) $data['warranty_period_months'])->toDateString(),
            'status' => Warranty::ACTIVE,
            'business_type' => Setting::activeBusinessType(),
            'created_by' => $request->user()->id,
        ]);

        if ($serial) {
            app(DeviceLifecycleService::class)->record(
                $serial,
                'warranty_registered',
                'Warranty registered for '.$data['warranty_period_months'].' month(s)',
                ['warranty_id' => $warranty->id, 'end_date' => $warranty->end_date?->toDateString()],
                $request->user()?->id
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Warranty registered',
            'data' => $this->presentWarranty($warranty->load('product:id,name', 'customer:id,name')),
        ], 201);
    }

    public function updateWarranty(Request $request, Warranty $warranty)
    {
        $this->assertInActiveBusiness($warranty);

        $data = $request->validate([
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'warranty_period_months' => 'required|integer|min:1|max:120',
            'start_date' => 'required|date',
        ]);

        $start = \Carbon\Carbon::parse($data['start_date']);
        $warranty->update([
            'customer_name' => $data['customer_name'],
            'customer_phone' => $data['customer_phone'] ?? null,
            'warranty_period_months' => (int) $data['warranty_period_months'],
            'start_date' => $start->toDateString(),
            'end_date' => $start->copy()->addMonths((int) $data['warranty_period_months'])->toDateString(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Warranty updated',
            'data' => $this->presentWarranty($warranty->load('product:id,name', 'customer:id,name')),
        ]);
    }

    public function claimWarranty(Request $request, Warranty $warranty)
    {
        $this->assertInActiveBusiness($warranty);

        $data = $request->validate(['claim_reason' => 'required|string|max:500']);

        $claim = DB::transaction(function () use ($data, $warranty, $request) {
            $warranty->update(['status' => Warranty::CLAIMED, 'claim_reason' => $data['claim_reason']]);

            $claim = WarrantyClaim::create([
                'claim_number' => $this->nextNumber('WCL'),
                'warranty_id' => $warranty->id,
                'serial_id' => $warranty->serial_id,
                'product_id' => $warranty->product_id,
                'customer_id' => $warranty->customer_id,
                'customer_name' => $warranty->customer_name,
                'customer_phone' => $warranty->customer_phone,
                'issue' => $data['claim_reason'],
                'status' => WarrantyClaim::OPEN,
                'claim_date' => now()->toDateString(),
                'business_type' => $warranty->business_type ?? Setting::activeBusinessType(),
                'created_by' => $request->user()?->id,
            ]);

            if ($warranty->serial_id) {
                $serial = ProductSerial::find($warranty->serial_id);
                if ($serial) {
                    app(DeviceLifecycleService::class)->record(
                        $serial,
                        'warranty_claimed',
                        $data['claim_reason'],
                        ['warranty_id' => $warranty->id, 'claim_id' => $claim->id],
                        $request->user()?->id
                    );
                }
            }

            return $claim;
        });

        return response()->json([
            'success' => true,
            'message' => 'Warranty claim recorded',
            'data' => array_merge($this->presentWarranty($warranty->fresh('product:id,name')), [
                'claim' => ['id' => $claim->id, 'claim_number' => $claim->claim_number, 'status' => $claim->status],
            ]),
        ]);
    }

    public function voidWarranty(Warranty $warranty)
    {
        $this->assertInActiveBusiness($warranty);
        $warranty->update(['status' => Warranty::VOID]);

        return response()->json([
            'success' => true,
            'message' => 'Warranty voided',
            'data' => $this->presentWarranty($warranty->fresh('product:id,name')),
        ]);
    }

    /**
     * Look up a warranty by serial/IMEI or customer phone.
     */
    public function warrantyLookup(Request $request)
    {
        $data = $request->validate([
            'serial' => 'nullable|string|max:80',
            'phone' => 'nullable|string|max:30',
        ]);

        if (empty($data['serial']) && empty($data['phone'])) {
            throw ValidationException::withMessages(['serial' => 'Provide a serial or phone to look up.']);
        }

        $query = Warranty::with('product:id,name,sku', 'customer:id,name,phone', 'serial:id,serial_number')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            })
            ->where(function ($q) use ($data) {
                if (! empty($data['serial'])) {
                    $q->where(fn ($sub) => $sub->whereHas('serial', fn ($s) => $s->where('serial_number', $data['serial']))
                          ->orWhereHas('product', fn ($p) => $p->where('barcode', $data['serial'])));
                }
                if (! empty($data['phone'])) {
                    $q->where('customer_phone', $data['phone']);
                }
            });

        $rows = $query->latest()->get()->map(fn ($w) => $this->presentWarranty($w))->values();

        return response()->json([
            'success' => true,
            'message' => 'Warranty lookup complete',
            'data' => ['items' => $rows, 'count' => $rows->count()],
        ]);
    }

    // ---- Repairs ------------------------------------------------------------

    public function repairs(Request $request)
    {
        $query = RepairJob::with('product:id,name,sku', 'customer:id,name,phone')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            });

        if ($request->has('status') && $request->input('status') !== '') {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('job_number', 'like', "%{$term}%")
                  ->orWhere('customer_name', 'like', "%{$term}%")
                  ->orWhere('customer_phone', 'like', "%{$term}%")
                  ->orWhere('device_model', 'like', "%{$term}%");
            });
        }

        return response()->json([
            'success' => true,
            'message' => 'Repair jobs retrieved',
            'data' => $query->latest()->limit(300)->get()->map(fn ($r) => $this->presentRepair($r))->values(),
        ]);
    }

    public function storeRepair(Request $request)
    {
        $data = $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'product_id' => 'nullable|integer|exists:products,id',
            'serial_id' => 'nullable|integer|exists:product_serials,id',
            'device_brand' => 'nullable|string|max:80',
            'device_model' => 'nullable|string|max:120',
            'issue_description' => 'required|string|max:2000',
            'technician' => 'nullable|string|max:100',
            'technician_id' => 'nullable|integer|exists:technicians,id',
            'service_center_id' => 'nullable|integer|exists:service_centers,id',
            'inspection_notes' => 'nullable|string|max:2000',
            'diagnosis_notes' => 'nullable|string|max:2000',
            'labour_charges' => 'nullable|numeric|min:0',
            'other_charges' => 'nullable|numeric|min:0',
            'estimated_cost' => 'nullable|numeric|min:0',
            'advance_paid' => 'nullable|numeric|min:0',
            'priority' => 'nullable|string|in:normal,high,urgent',
            'repair_warranty_days' => 'nullable|integer|min:0|max:3650',
            'delivery_date' => 'nullable|date',
            'parts' => 'nullable|array',
            'parts.*.part_name' => 'required|string|max:150',
            'parts.*.quantity' => 'nullable|numeric|min:0',
            'parts.*.unit_price' => 'nullable|numeric|min:0',
            'parts.*.product_id' => 'nullable|integer|exists:products,id',
        ]);

        if (! empty($data['product_id'])) {
            $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        }

        $repair = DB::transaction(function () use ($data, $request) {
            $job = RepairJob::create([
                'job_number' => $this->nextNumber('RJB'),
                'customer_id' => $data['customer_id'] ?? null,
                'customer_name' => $data['customer_name'],
                'customer_phone' => $data['customer_phone'] ?? null,
                'product_id' => $data['product_id'] ?? null,
                'serial_id' => $data['serial_id'] ?? null,
                'service_center_id' => $data['service_center_id'] ?? null,
                'device_brand' => $data['device_brand'] ?? null,
                'device_model' => $data['device_model'] ?? null,
                'issue_description' => $data['issue_description'],
                'status' => RepairJob::RECEIVED,
                'approval_status' => RepairJob::APPROVAL_PENDING,
                'received_at' => now(),
                'technician' => $data['technician'] ?? null,
                'technician_id' => $data['technician_id'] ?? null,
                'inspection_notes' => $data['inspection_notes'] ?? null,
                'diagnosis_notes' => $data['diagnosis_notes'] ?? null,
                'labour_charges' => $data['labour_charges'] ?? 0,
                'other_charges' => $data['other_charges'] ?? 0,
                'estimated_cost' => $data['estimated_cost'] ?? null,
                'advance_paid' => $data['advance_paid'] ?? 0,
                'priority' => $data['priority'] ?? 'normal',
                'repair_warranty_days' => $data['repair_warranty_days'] ?? null,
                'delivery_date' => $data['delivery_date'] ?? null,
                'business_type' => Setting::activeBusinessType(),
                'created_by' => $request->user()->id,
            ]);

            if (! empty($data['serial_id'])) {
                $serial = ProductSerial::find($data['serial_id']);
                if ($serial) {
                    app(DeviceLifecycleService::class)->record(
                        $serial,
                        'repair_created',
                        'Repair job '.$job->job_number.' opened',
                        ['repair_job_id' => $job->id],
                        $request->user()?->id
                    );
                }
            }

            foreach ($data['parts'] ?? [] as $part) {
                $qty = (float) ($part['quantity'] ?? 1);
                $price = (float) ($part['unit_price'] ?? 0);
                $job->parts()->create([
                    'product_id' => $part['product_id'] ?? null,
                    'part_name' => $part['part_name'],
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'total' => round($qty * $price, 2),
                ]);
            }
            $job->recomputeBalance();

            return $job;
        });

        return response()->json([
            'success' => true,
            'message' => 'Repair job created',
            'data' => $this->presentRepair($repair->load('product:id,name', 'customer:id,name', 'parts')),
        ], 201);
    }

    public function repairDetail(RepairJob $repairJob)
    {
        $this->assertInActiveBusiness($repairJob);

        return response()->json([
            'success' => true,
            'message' => 'Repair job retrieved',
            'data' => $this->presentRepair($repairJob->load('product:id,name', 'customer:id,name', 'parts', 'serial:id,serial_number')),
        ]);
    }

    public function updateRepair(Request $request, RepairJob $repairJob)
    {
        $this->assertInActiveBusiness($repairJob);

        $data = $request->validate([
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'device_brand' => 'nullable|string|max:80',
            'device_model' => 'nullable|string|max:120',
            'issue_description' => 'required|string|max:2000',
            'technician' => 'nullable|string|max:100',
            'technician_id' => 'nullable|integer|exists:technicians,id',
            'service_center_id' => 'nullable|integer|exists:service_centers,id',
            'inspection_notes' => 'nullable|string|max:2000',
            'diagnosis_notes' => 'nullable|string|max:2000',
            'labour_charges' => 'nullable|numeric|min:0',
            'other_charges' => 'nullable|numeric|min:0',
            'estimated_cost' => 'nullable|numeric|min:0',
            'priority' => 'nullable|string|in:normal,high,urgent',
            'repair_warranty_days' => 'nullable|integer|min:0|max:3650',
            'delivery_date' => 'nullable|date',
        ]);

        $repairJob->update($data);
        $repairJob->recomputeBalance();

        return response()->json([
            'success' => true,
            'message' => 'Repair job updated',
            'data' => $this->presentRepair($repairJob->fresh('product:id,name', 'customer:id,name', 'parts')),
        ]);
    }

    public function repairStatus(Request $request, RepairJob $repairJob)
    {
        $this->assertInActiveBusiness($repairJob);

        $data = $request->validate(['status' => ['required', Rule::in(RepairJob::STATUSES)]]);

        $updates = ['status' => $data['status']];
        if ($data['status'] === RepairJob::DELIVERED) {
            $updates['delivered_at'] = now();
            if ($repairJob->repair_warranty_days) {
                $updates['warranty_end_date'] = now()->addDays((int) $repairJob->repair_warranty_days)->toDateString();
            }
        }

        $repairJob->update($updates);

        if ($repairJob->serial_id) {
            $serial = ProductSerial::find($repairJob->serial_id);
            if ($serial) {
                app(DeviceLifecycleService::class)->record(
                    $serial,
                    $data['status'] === RepairJob::DELIVERED ? 'repair_delivered' : 'repair_status',
                    'Repair '.$repairJob->job_number.' → '.$data['status'],
                    ['repair_job_id' => $repairJob->id, 'status' => $data['status']],
                    $request->user()?->id
                );
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Repair status updated',
            'data' => $this->presentRepair($repairJob->fresh('product:id,name', 'parts')),
        ]);
    }

    public function storeRepairPart(Request $request, RepairJob $repairJob)
    {
        $this->assertInActiveBusiness($repairJob);

        $data = $request->validate([
            'part_name' => 'required|string|max:150',
            'quantity' => 'nullable|numeric|min:0',
            'unit_price' => 'nullable|numeric|min:0',
            'product_id' => 'nullable|integer|exists:products,id',
        ]);

        if (! empty($data['product_id'])) {
            $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        }

        $qty = (float) ($data['quantity'] ?? 1);
        $price = (float) ($data['unit_price'] ?? 0);
        $part = DB::transaction(function () use ($data, $qty, $price, $repairJob) {
            $part = $repairJob->parts()->create([
                'product_id' => $data['product_id'] ?? null,
                'part_name' => $data['part_name'],
                'quantity' => $qty,
                'unit_price' => $price,
                'total' => round($qty * $price, 2),
            ]);
            $repairJob->recomputeBalance();

            return $part;
        });

        return response()->json([
            'success' => true,
            'message' => 'Repair part added',
            'data' => $this->presentRepair($repairJob->fresh('parts')),
        ], 201);
    }

    public function destroyRepairPart(RepairJob $repairJob, RepairJobPart $part)
    {
        $this->assertInActiveBusiness($repairJob);

        // The nested part must belong to the route's repair job.
        if ((int) $part->repair_job_id !== (int) $repairJob->id) {
            abort(404, 'Repair part not found on this repair job.');
        }

        DB::transaction(function () use ($part, $repairJob) {
            $part->delete();
            $repairJob->recomputeBalance();
        });

        return response()->json([
            'success' => true,
            'message' => 'Repair part removed',
            'data' => $this->presentRepair($repairJob->fresh('parts')),
        ]);
    }

    public function repairAdvance(Request $request, RepairJob $repairJob)
    {
        $this->assertInActiveBusiness($repairJob);

        $data = $request->validate(['amount' => 'required|numeric|gt:0']);
        $repairJob->advance_paid = round((float) $repairJob->advance_paid + (float) $data['amount'], 2);
        $repairJob->recomputeBalance();

        return response()->json([
            'success' => true,
            'message' => 'Advance recorded',
            'data' => $this->presentRepair($repairJob->fresh('parts')),
        ]);
    }

    // ---- Installments -------------------------------------------------------

    public function installments(Request $request)
    {
        $this->sweepOverdue();

        $query = InstallmentPlan::with('customer:id,name,phone', 'product:id,name')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            });

        if ($request->has('status') && $request->input('status') !== '') {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('plan_number', 'like', "%{$term}%")
                  ->orWhere('customer_name', 'like', "%{$term}%")
                  ->orWhere('customer_phone', 'like', "%{$term}%");
            });
        }

        return response()->json([
            'success' => true,
            'message' => 'Installment plans retrieved',
            'data' => $query->latest()->limit(300)->get()->map(fn ($p) => $this->presentInstallment($p))->values(),
        ]);
    }

    public function storeInstallment(Request $request)
    {
        $data = $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'product_id' => 'nullable|integer|exists:products,id',
            'total_amount' => 'required|numeric|gt:0',
            'down_payment' => 'nullable|numeric|min:0',
            'months' => 'required|integer|min:1|max:60',
            'interest_percent' => 'nullable|numeric|min:0|max:100',
            'processing_fee' => 'nullable|numeric|min:0',
            'finance_provider' => 'nullable|string|max:100',
            'finance_reference' => 'nullable|string|max:100',
            'start_date' => 'required|date',
        ]);

        if (! empty($data['product_id'])) {
            $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        }

        $down = (float) ($data['down_payment'] ?? 0);
        $total = (float) $data['total_amount'];
        $financed = max(0, $total - $down);
        $months = (int) $data['months'];
        $interest = (float) ($data['interest_percent'] ?? 0);
        $withInterest = $financed * (1 + $interest / 100);
        $monthly = round($withInterest / $months, 2);

        $plan = DB::transaction(function () use ($data, $down, $total, $financed, $months, $interest, $monthly, $withInterest, $request) {
            $start = \Carbon\Carbon::parse($data['start_date']);
            $plan = InstallmentPlan::create([
                'plan_number' => $this->nextNumber('INS'),
                'customer_id' => $data['customer_id'] ?? null,
                'customer_name' => $data['customer_name'],
                'customer_phone' => $data['customer_phone'] ?? null,
                'product_id' => $data['product_id'] ?? null,
                'total_amount' => $total,
                'down_payment' => $down,
                'financed_amount' => $financed,
                'months' => $months,
                'interest_percent' => $interest,
                'monthly_installment' => $monthly,
                'processing_fee' => $data['processing_fee'] ?? 0,
                'finance_provider' => $data['finance_provider'] ?? null,
                'finance_reference' => $data['finance_reference'] ?? null,
                'start_date' => $start->toDateString(),
                'next_due_date' => $start->copy()->addMonth()->toDateString(),
                'status' => InstallmentPlan::ACTIVE,
                'business_type' => Setting::activeBusinessType(),
                'created_by' => $request->user()->id,
            ]);

            for ($i = 1; $i <= $months; $i++) {
                $plan->payments()->create([
                    'installment_no' => $i,
                    'amount' => $i === $months ? round($withInterest - ($monthly * ($months - 1)), 2) : $monthly,
                    'due_date' => $start->copy()->addMonths($i)->toDateString(),
                    'status' => InstallmentPayment::PENDING,
                ]);
            }

            return $plan;
        });

        return response()->json([
            'success' => true,
            'message' => 'Installment plan created — '.$months.' monthly installment(s)',
            'data' => $this->presentInstallment($plan->load('customer:id,name', 'product:id,name', 'payments')),
        ], 201);
    }

    public function installmentDetail(InstallmentPlan $installmentPlan)
    {
        $this->assertInActiveBusiness($installmentPlan);

        return response()->json([
            'success' => true,
            'message' => 'Installment plan retrieved',
            'data' => $this->presentInstallment($installmentPlan->load('customer:id,name', 'product:id,name', 'payments')),
        ]);
    }

    public function installmentStatus(Request $request, InstallmentPlan $installmentPlan)
    {
        $this->assertInActiveBusiness($installmentPlan);

        $data = $request->validate(['status' => ['required', Rule::in(InstallmentPlan::STATUSES)]]);
        $installmentPlan->update(['status' => $data['status']]);

        return response()->json([
            'success' => true,
            'message' => 'Installment status updated',
            'data' => $this->presentInstallment($installmentPlan->fresh('customer:id,name', 'product:id,name', 'payments')),
        ]);
    }

    /**
     * Record a payment against the next pending installment (or a specific one).
     */
    public function storeInstallmentPayment(Request $request, InstallmentPlan $installmentPlan)
    {
        $this->assertInActiveBusiness($installmentPlan);

        $data = $request->validate([
            'installment_no' => 'nullable|integer|min:1',
            'amount' => 'required|numeric|gt:0',
            'payment_method' => 'nullable|string|max:40',
            'pos_payment_id' => 'nullable|integer|exists:payments,id',
            'paid_date' => 'nullable|date',
        ]);

        $target = null;
        if (! empty($data['installment_no'])) {
            $target = $installmentPlan->payments()->where('installment_no', $data['installment_no'])->first();
        }
        if (! $target) {
            $target = $installmentPlan->payments()->where('status', '!=', InstallmentPayment::PAID)
                ->orderBy('installment_no')->first();
        }
        if (! $target) {
            throw ValidationException::withMessages(['installment_no' => 'All installments are already paid.']);
        }

        $payment = DB::transaction(function () use ($data, $target, $installmentPlan) {
            $target->update([
                'amount' => round((float) $data['amount'], 2),
                'paid_date' => $data['paid_date'] ?? now()->toDateString(),
                'status' => InstallmentPayment::PAID,
                'payment_method' => $data['payment_method'] ?? null,
                'pos_payment_id' => $data['pos_payment_id'] ?? null,
            ]);
            $installmentPlan->recompute();

            return $target;
        });

        return response()->json([
            'success' => true,
            'message' => 'Installment payment recorded',
            'data' => $this->presentInstallment($installmentPlan->fresh('customer:id,name', 'product:id,name', 'payments')),
        ], 201);
    }

    // ---- Trade-ins ----------------------------------------------------------

    public function tradeIns(Request $request)
    {
        $query = TradeIn::with('customer:id,name,phone', 'oldProduct:id,name', 'newProduct:id,name')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            });

        if ($request->has('status') && $request->input('status') !== '') {
            $query->where('status', $request->input('status'));
        }
        if ($request->has('mode') && $request->input('mode') !== '') {
            $query->where('mode', $request->input('mode'));
        }
        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('trade_number', 'like', "%{$term}%")
                  ->orWhere('customer_name', 'like', "%{$term}%")
                  ->orWhere('old_serial_number', 'like', "%{$term}%");
            });
        }

        return response()->json([
            'success' => true,
            'message' => 'Trade-ins retrieved',
            'data' => $query->latest()->limit(300)->get()->map(fn ($t) => $this->presentTradeIn($t))->values(),
        ]);
    }

    public function storeTradeIn(Request $request)
    {
        $data = $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'old_product_id' => 'nullable|integer|exists:products,id',
            'old_product_name' => 'required|string|max:150',
            'old_serial_id' => 'nullable|integer|exists:product_serials,id',
            'old_serial_number' => 'nullable|string|max:80',
            'device_condition' => ['nullable', Rule::in(TradeIn::CONDITIONS)],
            'valuation_notes' => 'nullable|string|max:2000',
            'cost_value' => 'nullable|numeric|min:0',
            'inspected_by' => 'nullable|string|max:100',
            'exchange_adjustment' => 'nullable|numeric',
            'trade_value' => 'required|numeric|min:0',
            'new_product_id' => 'nullable|integer|exists:products,id',
            'new_serial_id' => 'nullable|integer|exists:product_serials,id',
            'new_serial_number' => 'nullable|string|max:80',
            'price_difference' => 'nullable|numeric',
            'mode' => ['nullable', Rule::in(TradeIn::MODES)],
            'pos_order_id' => 'nullable|integer|exists:pos_orders,id',
        ]);

        if (! empty($data['new_product_id'])) {
            $this->assertProductIdInActiveBusiness((int) $data['new_product_id']);
        }

        $trade = DB::transaction(function () use ($data, $request) {
            // price_difference = new product price - trade value (collect + / refund -).
            $priceDiff = $data['price_difference'] ?? null;
            if ($priceDiff === null && ! empty($data['new_product_id'])) {
                $newProduct = \App\Models\Product::find($data['new_product_id']);
                $priceDiff = round((float) $newProduct->selling_price - (float) $data['trade_value'], 2);
            }

            $lifecycle = app(DeviceLifecycleService::class);
            $userId = $request->user()?->id;
            $oldSerialNumber = isset($data['old_serial_number']) ? trim((string) $data['old_serial_number']) : null;
            if ($oldSerialNumber === '') {
                $oldSerialNumber = null;
            }
            $usedSerial = null;

            // Acquired unit enters used inventory: reuse an existing serial record
            // (customer's unit) or create a new used-in-stock unit when the old
            // product is known.
            if (! empty($data['old_serial_id'])) {
                $usedSerial = ProductSerial::find($data['old_serial_id']);
            } elseif ($oldSerialNumber) {
                $usedSerial = ProductSerial::where('serial_number', $oldSerialNumber)->first();
            }
            if ($usedSerial) {
                $previousStatus = $usedSerial->status;
                $usedSerial->update([
                    'status' => ProductSerial::IN_STOCK,
                    'condition' => ProductSerial::CONDITION_USED,
                    'cost_price' => $data['cost_value'] ?? $data['trade_value'],
                    'acquisition_type' => $data['mode'] ?? TradeIn::TRADE_IN,
                    'customer_id' => null,
                    'pos_order_item_id' => null,
                    'activated_at' => null,
                    'final_status' => null,
                ]);
                $lifecycle->record(
                    $usedSerial,
                    $data['mode'] ?? TradeIn::TRADE_IN,
                    'Device acquired via trade-in / buyback',
                    ['trade_value' => $data['trade_value'], 'previous_status' => $previousStatus],
                    $userId
                );
            } elseif ($oldSerialNumber && ! empty($data['old_product_id'])) {
                $this->assertProductIdInActiveBusiness((int) $data['old_product_id']);
                $usedSerial = ProductSerial::create([
                    'product_id' => $data['old_product_id'],
                    'serial_number' => $oldSerialNumber,
                    'status' => ProductSerial::IN_STOCK,
                    'condition' => ProductSerial::CONDITION_USED,
                    'grade' => $data['device_condition'] ?? null,
                    'acquisition_type' => $data['mode'] ?? TradeIn::TRADE_IN,
                    'cost_price' => $data['cost_value'] ?? $data['trade_value'],
                    'notes' => $data['valuation_notes'] ?? null,
                ]);
                $lifecycle->record(
                    $usedSerial,
                    $data['mode'] ?? TradeIn::TRADE_IN,
                    'Used device acquired into inventory',
                    ['trade_value' => $data['trade_value']],
                    $userId
                );
            }

            if (! empty($data['new_serial_id'])) {
                $newSerial = ProductSerial::find($data['new_serial_id']);
                if ($newSerial) {
                    $lifecycle->record(
                        $newSerial,
                        $data['mode'] ?? TradeIn::TRADE_IN,
                        'Linked to '.$data['mode'].' '.$data['old_product_name'],
                        ['trade_value' => $data['trade_value'], 'price_difference' => $priceDiff ?? 0],
                        $userId
                    );
                }
            }

            return TradeIn::create([
                'trade_number' => $this->nextNumber('TIN'),
                'customer_id' => $data['customer_id'] ?? null,
                'customer_name' => $data['customer_name'],
                'customer_phone' => $data['customer_phone'] ?? null,
                'old_product_id' => $data['old_product_id'] ?? null,
                'old_product_name' => $data['old_product_name'],
                'old_serial_id' => $data['old_serial_id'] ?? null,
                'old_serial_number' => $oldSerialNumber,
                'device_condition' => $data['device_condition'] ?? null,
                'valuation_notes' => $data['valuation_notes'] ?? null,
                'cost_value' => $data['cost_value'] ?? $data['trade_value'],
                'inspected_by' => $data['inspected_by'] ?? null,
                'used_serial_id' => $usedSerial?->id,
                'exchange_adjustment' => $data['exchange_adjustment'] ?? ($priceDiff ?? 0),
                'trade_value' => $data['trade_value'],
                'new_product_id' => $data['new_product_id'] ?? null,
                'new_serial_id' => $data['new_serial_id'] ?? null,
                'new_serial_number' => $data['new_serial_number'] ?? null,
                'price_difference' => $priceDiff ?? 0,
                'mode' => $data['mode'] ?? TradeIn::TRADE_IN,
                'pos_order_id' => $data['pos_order_id'] ?? null,
                'status' => TradeIn::COMPLETED,
                'business_type' => Setting::activeBusinessType(),
                'created_by' => $userId,
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Trade-in recorded',
            'data' => $this->presentTradeIn($trade->load('customer:id,name', 'oldProduct:id,name', 'newProduct:id,name', 'usedSerial:id,serial_number,status,condition')),
        ], 201);
    }

    public function voidTradeIn(TradeIn $tradeIn)
    {
        $this->assertInActiveBusiness($tradeIn);

        DB::transaction(function () use ($tradeIn) {
            $tradeIn->update(['status' => TradeIn::VOID]);

            if ($tradeIn->used_serial_id) {
                $used = ProductSerial::find($tradeIn->used_serial_id);
                if ($used && $used->status === ProductSerial::IN_STOCK) {
                    $used->update(['status' => ProductSerial::RETURNED, 'final_status' => 'returned']);
                    app(DeviceLifecycleService::class)->record(
                        $used,
                        'trade_in_void',
                        'Trade-in '.$tradeIn->trade_number.' voided — device returned to customer'
                    );
                }
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Trade-in voided',
            'data' => $this->presentTradeIn($tradeIn->fresh('customer:id,name')),
        ]);
    }

    // ---- Reports ------------------------------------------------------------

    /**
     * Serial stock by status and product.
     */
    public function serialStockReport(Request $request)
    {
        $rows = ProductSerial::with('product:id,name,sku')
            ->whereHas('product', Setting::activeBusinessScope())
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')->get();
        $byProduct = ProductSerial::with('product:id,name,sku')
            ->whereHas('product', Setting::activeBusinessScope())
            ->selectRaw('product_id, COUNT(*) as total')
            ->where('status', ProductSerial::IN_STOCK)
            ->groupBy('product_id')->orderByDesc('total')->limit(50)->get();

        return response()->json([
            'success' => true,
            'message' => 'Serial stock report retrieved',
            'data' => [
                'by_status' => $rows,
                'by_product' => $byProduct->map(fn ($r) => [
                    'product' => $r->product ? ['id' => $r->product->id, 'name' => $r->product->name] : null,
                    'in_stock' => $r->total,
                ])->values(),
            ],
        ]);
    }

    /**
     * Warranties expiring within N days (default 30).
     */
    public function warrantyExpiryReport(Request $request)
    {
        $data = $request->validate(['days' => 'nullable|integer|min:1|max:365']);
        $days = (int) ($data['days'] ?? 30);
        $to = now()->addDays($days)->endOfDay();

        $rows = Warranty::with('product:id,name,sku', 'customer:id,name,phone')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            })
            ->where('status', Warranty::ACTIVE)
            ->where('end_date', '<=', $to->toDateString())
            ->orderBy('end_date')
            ->limit(300)
            ->get()
            ->map(fn ($w) => $this->presentWarranty($w))->values();

        return response()->json([
            'success' => true,
            'message' => 'Warranty expiry report retrieved',
            'data' => ['days' => $days, 'items' => $rows, 'count' => $rows->count()],
        ]);
    }

    /**
     * Installment aging: outstanding, overdue amount and schedule status.
     */
    public function installmentReport(Request $request)
    {
        $this->sweepOverdue();

        $plans = InstallmentPlan::with('payments')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            })
            ->get();

        $data = $plans->map(fn ($p) => [
            'id' => $p->id,
            'plan_number' => $p->plan_number,
            'customer_name' => $p->customer_name,
            'customer_phone' => $p->customer_phone,
            'financed_amount' => (float) $p->financed_amount,
            'monthly_installment' => (float) $p->monthly_installment,
            'total_paid' => $p->totalPaid(),
            'outstanding' => round((float) $p->financed_amount - $p->totalPaid(), 2),
            'overdue_count' => $p->payments()->where('status', InstallmentPayment::OVERDUE)->count(),
            'status' => $p->status,
            'next_due_date' => $p->next_due_date?->toDateString(),
        ])->values();

        return response()->json([
            'success' => true,
            'message' => 'Installment report retrieved',
            'data' => [
                'totals' => [
                    'plans' => $plans->count(),
                    'active' => $plans->where('status', InstallmentPlan::ACTIVE)->count(),
                    'overdue_plans' => $plans->where('status', InstallmentPlan::DEFAULTED)->count(),
                    'outstanding' => round($data->sum('outstanding'), 2),
                ],
                'rows' => $data,
            ],
        ]);
    }

    /**
     * Overdue installments (reminder list).
     */
    public function installmentOverdue(Request $request)
    {
        $this->sweepOverdue();

        $rows = InstallmentPlan::with('customer:id,name,phone', 'product:id,name', 'payments')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            })
            ->where('status', InstallmentPlan::DEFAULTED)
            ->latest()
            ->limit(300)
            ->get()
            ->map(fn ($p) => $this->presentInstallment($p))->values();

        return response()->json([
            'success' => true,
            'message' => 'Overdue installments retrieved',
            'data' => ['items' => $rows, 'count' => $rows->count()],
        ]);
    }

    /**
     * Repair jobs report: count/status breakdown + revenue over a window.
     */
    public function repairReport(Request $request)
    {
        [$from, $to] = $this->range($request);

        $query = RepairJob::where(function ($q) {
            $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
        })->whereBetween('created_at', [$from, $to]);

        $byStatus = (clone $query)->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')->get();
        $totals = (clone $query)->get();

        return response()->json([
            'success' => true,
            'message' => 'Repair report retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'by_status' => $byStatus,
                'totals' => [
                    'jobs' => $totals->count(),
                    'labour' => round($totals->sum('labour_charges'), 2),
                    'parts' => round($totals->sum('parts_cost'), 2),
                    'advance' => round($totals->sum('advance_paid'), 2),
                    'balance_due' => round($totals->sum('balance_due'), 2),
                    'delivered' => $totals->where('status', RepairJob::DELIVERED)->count(),
                ],
            ],
        ]);
    }

    // ---- Helpers ------------------------------------------------------------

    private function range(Request $request): array
    {
        $from = $request->input('from') ? \Carbon\Carbon::parse($request->input('from'))->startOfDay() : now()->startOfMonth();
        $to = $request->input('to') ? \Carbon\Carbon::parse($request->input('to'))->endOfDay() : now()->endOfDay();

        return [$from, $to];
    }

    /**
     * Mark pending installments whose due_date has passed as overdue.
     */
    private function sweepOverdue(): void
    {
        InstallmentPayment::where('status', InstallmentPayment::PENDING)
            ->where('due_date', '<', now()->toDateString())
            ->update(['status' => InstallmentPayment::OVERDUE]);

        InstallmentPlan::where('status', InstallmentPlan::ACTIVE)
            ->whereHas('payments', fn ($q) => $q->where('status', InstallmentPayment::OVERDUE))
            ->update(['status' => InstallmentPlan::DEFAULTED]);
    }

    private function nextNumber(string $prefix): string
    {
        $base = $prefix.'-'.now()->format('ymd');
        $n = 0;
        while ($this->existsFor($prefix, $base.($n ? '-'.$n : ''))) {
            $n++;
        }

        return $base.($n ? '-'.$n : '');
    }

    private function existsFor(string $prefix, string $number): bool
    {
        return match ($prefix) {
            'RJB' => RepairJob::where('job_number', $number)->exists(),
            'INS' => InstallmentPlan::where('plan_number', $number)->exists(),
            'TIN' => TradeIn::where('trade_number', $number)->exists(),
            'WCL' => WarrantyClaim::where('claim_number', $number)->exists(),
            default => false,
        };
    }

    private function presentSerial(ProductSerial $s): array
    {
        return [
            'id' => $s->id,
            'product_id' => $s->product_id,
            'product' => $s->relationLoaded('product') && $s->product ? ['id' => $s->product->id, 'name' => $s->product->name, 'sku' => $s->product->sku] : null,
            'device_model' => $s->relationLoaded('deviceModel') && $s->deviceModel ? ['id' => $s->deviceModel->id, 'name' => $s->deviceModel->name] : null,
            'customer' => $s->relationLoaded('customer') && $s->customer ? ['id' => $s->customer->id, 'name' => $s->customer->name, 'phone' => $s->customer->phone] : null,
            'serial_number' => $s->serial_number,
            'imei1' => $s->imei1,
            'imei2' => $s->imei2,
            'status' => $s->status,
            'condition' => $s->condition,
            'grade' => $s->grade,
            'acquisition_type' => $s->acquisition_type,
            'cost_price' => $s->cost_price !== null ? (float) $s->cost_price : null,
            'supplier_warranty_months' => $s->supplier_warranty_months,
            'supplier_warranty_end' => $s->supplier_warranty_end?->toDateString(),
            'activated_at' => $s->activated_at?->toDateTimeString(),
            'final_status' => $s->final_status,
            'notes' => $s->notes,
            'created_at' => $s->created_at,
        ];
    }

    private function presentWarranty(Warranty $w): array
    {
        return [
            'id' => $w->id,
            'product' => $w->relationLoaded('product') && $w->product ? ['id' => $w->product->id, 'name' => $w->product->name] : null,
            'serial' => $w->relationLoaded('serial') && $w->serial ? ['id' => $w->serial->id, 'serial_number' => $w->serial->serial_number] : null,
            'customer' => $w->relationLoaded('customer') && $w->customer ? ['id' => $w->customer->id, 'name' => $w->customer->name] : null,
            'customer_name' => $w->customer_name,
            'customer_phone' => $w->customer_phone,
            'warranty_period_months' => $w->warranty_period_months,
            'start_date' => $w->start_date?->toDateString(),
            'end_date' => $w->end_date?->toDateString(),
            'status' => $w->status,
            'claim_reason' => $w->claim_reason,
            'created_at' => $w->created_at,
        ];
    }

    private function presentRepair(RepairJob $r): array
    {
        return [
            'id' => $r->id,
            'job_number' => $r->job_number,
            'customer' => $r->relationLoaded('customer') && $r->customer ? ['id' => $r->customer->id, 'name' => $r->customer->name] : null,
            'customer_name' => $r->customer_name,
            'customer_phone' => $r->customer_phone,
            'product' => $r->relationLoaded('product') && $r->product ? ['id' => $r->product->id, 'name' => $r->product->name] : null,
            'serial' => $r->relationLoaded('serial') && $r->serial ? ['id' => $r->serial->id, 'serial_number' => $r->serial->serial_number] : null,
            'device_brand' => $r->device_brand,
            'device_model' => $r->device_model,
            'issue_description' => $r->issue_description,
            'status' => $r->status,
            'approval_status' => $r->approval_status,
            'approved_at' => $r->approved_at?->toDateTimeString(),
            'received_at' => $r->received_at?->toDateTimeString(),
            'delivered_at' => $r->delivered_at?->toDateTimeString(),
            'technician' => $r->technician,
            'technician_id' => $r->technician_id,
            'service_center' => $r->relationLoaded('serviceCenter') && $r->serviceCenter ? ['id' => $r->serviceCenter->id, 'name' => $r->serviceCenter->name] : null,
            'inspection_notes' => $r->inspection_notes,
            'diagnosis_notes' => $r->diagnosis_notes,
            'priority' => $r->priority,
            'repair_warranty_days' => $r->repair_warranty_days,
            'warranty_end_date' => $r->warranty_end_date?->toDateString(),
            'parts' => $r->relationLoaded('parts') ? $r->parts->map(fn ($p) => [
                'id' => $p->id, 'part_name' => $p->part_name, 'quantity' => $p->quantity,
                'unit_price' => $p->unit_price, 'total' => $p->total,
            ])->values() : [],
            'parts_cost' => (float) $r->parts_cost,
            'labour_charges' => (float) $r->labour_charges,
            'other_charges' => (float) $r->other_charges,
            'total_charges' => $r->totalCharges(),
            'estimated_cost' => $r->estimated_cost !== null ? (float) $r->estimated_cost : null,
            'advance_paid' => (float) $r->advance_paid,
            'balance_due' => (float) $r->balance_due,
            'delivery_date' => $r->delivery_date?->toDateString(),
            'created_at' => $r->created_at,
        ];
    }

    private function presentInstallment(InstallmentPlan $p): array
    {
        return [
            'id' => $p->id,
            'plan_number' => $p->plan_number,
            'customer' => $p->relationLoaded('customer') && $p->customer ? ['id' => $p->customer->id, 'name' => $p->customer->name] : null,
            'customer_name' => $p->customer_name,
            'customer_phone' => $p->customer_phone,
            'product' => $p->relationLoaded('product') && $p->product ? ['id' => $p->product->id, 'name' => $p->product->name] : null,
            'total_amount' => (float) $p->total_amount,
            'down_payment' => (float) $p->down_payment,
            'financed_amount' => (float) $p->financed_amount,
            'months' => $p->months,
            'interest_percent' => (float) $p->interest_percent,
            'monthly_installment' => (float) $p->monthly_installment,
            'processing_fee' => (float) $p->processing_fee,
            'finance_provider' => $p->finance_provider,
            'finance_reference' => $p->finance_reference,
            'approved_at' => $p->approved_at?->toDateTimeString(),
            'start_date' => $p->start_date?->toDateString(),
            'next_due_date' => $p->next_due_date?->toDateString(),
            'status' => $p->status,
            'total_paid' => $p->totalPaid(),
            'payments' => $p->relationLoaded('payments') ? $p->payments->map(fn ($pm) => [
                'id' => $pm->id, 'installment_no' => $pm->installment_no, 'amount' => (float) $pm->amount,
                'due_date' => $pm->due_date?->toDateString(), 'paid_date' => $pm->paid_date?->toDateString(),
                'status' => $pm->status, 'payment_method' => $pm->payment_method,
            ])->values() : [],
            'created_at' => $p->created_at,
        ];
    }

    private function presentTradeIn(TradeIn $t): array
    {
        return [
            'id' => $t->id,
            'trade_number' => $t->trade_number,
            'customer' => $t->relationLoaded('customer') && $t->customer ? ['id' => $t->customer->id, 'name' => $t->customer->name] : null,
            'customer_name' => $t->customer_name,
            'customer_phone' => $t->customer_phone,
            'old_product' => $t->relationLoaded('oldProduct') && $t->oldProduct ? ['id' => $t->oldProduct->id, 'name' => $t->oldProduct->name] : null,
            'old_product_name' => $t->old_product_name,
            'old_serial_number' => $t->old_serial_number,
            'device_condition' => $t->device_condition,
            'valuation_notes' => $t->valuation_notes,
            'cost_value' => $t->cost_value !== null ? (float) $t->cost_value : null,
            'inspected_by' => $t->inspected_by,
            'used_serial' => $t->relationLoaded('usedSerial') && $t->usedSerial ? ['id' => $t->usedSerial->id, 'serial_number' => $t->usedSerial->serial_number, 'status' => $t->usedSerial->status, 'condition' => $t->usedSerial->condition] : null,
            'exchange_adjustment' => $t->exchange_adjustment !== null ? (float) $t->exchange_adjustment : null,
            'trade_value' => (float) $t->trade_value,
            'new_product' => $t->relationLoaded('newProduct') && $t->newProduct ? ['id' => $t->newProduct->id, 'name' => $t->newProduct->name] : null,
            'new_product_name' => $t->new_product_name,
            'new_serial_number' => $t->new_serial_number,
            'price_difference' => (float) $t->price_difference,
            'mode' => $t->mode,
            'status' => $t->status,
            'created_at' => $t->created_at,
        ];
    }
}
