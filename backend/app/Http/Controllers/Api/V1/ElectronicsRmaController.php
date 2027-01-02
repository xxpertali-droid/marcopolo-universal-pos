<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\ProductSerial;
use App\Models\RmaRequest;
use App\Models\Setting;
use App\Services\Electronics\DeviceLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * RMA management — return merchandise to the supplier for repair, replacement
 * or credit. Opening an RMA moves a linked device to `in_rma`; closing it
 * returns the device to stock (or scraps it on rejection).
 */
class ElectronicsRmaController extends Controller
{
    use GuardsBusinessType;

    public function __construct(private readonly DeviceLifecycleService $lifecycle)
    {
    }

    public function index(Request $request)
    {
        $query = RmaRequest::with('supplier:id,name', 'product:id,name,sku', 'serial:id,serial_number,imei1,imei2', 'customer:id,name,phone')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            });

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('claim_type')) {
            $query->where('claim_type', $request->input('claim_type'));
        }
        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('rma_number', 'like', "%{$term}%")
                  ->orWhere('supplier_rma_number', 'like', "%{$term}%")
                  ->orWhere('customer_name', 'like', "%{$term}%")
                  ->orWhereHas('serial', fn ($s) => $s->where('serial_number', 'like', "%{$term}%")
                      ->orWhere('imei1', 'like', "%{$term}%")->orWhere('imei2', 'like', "%{$term}%"));
            });
        }

        return response()->json([
            'success' => true,
            'message' => 'RMA requests retrieved',
            'data' => $query->latest()->limit(300)->get()->map(fn ($r) => $this->present($r))->values(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'product_id' => 'nullable|integer|exists:products,id',
            'serial_id' => 'nullable|integer|exists:product_serials,id',
            'serial_number' => 'nullable|string|max:80',
            'imei' => 'nullable|string|max:20',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'customer_name' => 'nullable|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'reason' => 'required|string|max:2000',
            'claim_type' => ['nullable', Rule::in(RmaRequest::CLAIM_TYPES)],
        ]);

        if (! empty($data['product_id'])) {
            $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        }

        $serial = ! empty($data['serial_id']) ? ProductSerial::find($data['serial_id']) : null;
        if (! $serial && (! empty($data['serial_number']) || ! empty($data['imei']))) {
            $serial = ProductSerial::where(function ($q) use ($data) {
                if (! empty($data['imei'])) {
                    $q->where('imei1', $data['imei'])->orWhere('imei2', $data['imei']);
                }
                if (! empty($data['serial_number'])) {
                    $q->orWhere('serial_number', $data['serial_number']);
                }
            })->first();
        }
        if ($serial) {
            $this->assertProductInActiveBusiness($serial->product);
        }

        $rma = \Illuminate\Support\Facades\DB::transaction(function () use ($data, $serial, $request) {
            $rma = RmaRequest::create([
                'rma_number' => $this->nextNumber(),
                'supplier_id' => $data['supplier_id'] ?? $serial?->supplier_id,
                'product_id' => $data['product_id'] ?? $serial?->product_id,
                'serial_id' => $serial?->id,
                'customer_id' => $data['customer_id'] ?? null,
                'customer_name' => $data['customer_name'] ?? null,
                'customer_phone' => $data['customer_phone'] ?? null,
                'reason' => $data['reason'],
                'claim_type' => $data['claim_type'] ?? 'repair',
                'status' => RmaRequest::PENDING,
                'business_type' => Setting::activeBusinessType(),
                'created_by' => $request->user()?->id,
            ]);

            if ($serial) {
                $serial->update(['status' => ProductSerial::IN_RMA, 'final_status' => 'in_rma']);
                $this->lifecycle->record(
                    $serial,
                    'rma',
                    'RMA '.$rma->rma_number.' opened with supplier',
                    ['rma_id' => $rma->id, 'claim_type' => $rma->claim_type],
                    $request->user()?->id
                );
            }

            return $rma;
        });

        return response()->json([
            'success' => true,
            'message' => 'RMA request created',
            'data' => $this->present($rma->load('supplier:id,name', 'product:id,name', 'serial:id,serial_number', 'customer:id,name')),
        ], 201);
    }

    public function updateStatus(Request $request, RmaRequest $rmaRequest)
    {
        $this->assertInActiveBusiness($rmaRequest);
        $data = $request->validate([
            'status' => ['required', Rule::in(RmaRequest::STATUSES)],
            'supplier_rma_number' => 'nullable|string|max:80',
            'resolution_notes' => 'nullable|string|max:2000',
        ]);

        $updates = ['status' => $data['status']];
        if (! empty($data['supplier_rma_number'])) {
            $updates['supplier_rma_number'] = $data['supplier_rma_number'];
        }
        if (! empty($data['resolution_notes'])) {
            $updates['resolution_notes'] = $data['resolution_notes'];
        }
        if ($data['status'] === RmaRequest::SENT) {
            $updates['sent_at'] = now();
        }
        if (in_array($data['status'], [RmaRequest::REPLACEMENT_RECEIVED, RmaRequest::CREDITED, RmaRequest::REJECTED, RmaRequest::CLOSED], true)) {
            $updates['resolved_at'] = now();
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($rmaRequest, $updates, $data, $request) {
            $rmaRequest->update($updates);

            if ($rmaRequest->serial_id) {
                $serial = ProductSerial::find($rmaRequest->serial_id);
                if ($serial) {
                    $terminal = [RmaRequest::REPLACEMENT_RECEIVED, RmaRequest::CREDITED, RmaRequest::CLOSED];
                    if (in_array($data['status'], $terminal, true)) {
                        $serial->update(['status' => ProductSerial::IN_STOCK, 'final_status' => null]);
                    } elseif ($data['status'] === RmaRequest::REJECTED) {
                        $serial->update(['status' => ProductSerial::IN_STOCK, 'final_status' => 'rma_rejected']);
                    }
                    $this->lifecycle->record(
                        $serial,
                        'rma_status',
                        'RMA '.$rmaRequest->rma_number.' → '.$data['status'],
                        ['rma_id' => $rmaRequest->id, 'status' => $data['status']],
                        $request->user()?->id
                    );
                }
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'RMA status updated',
            'data' => $this->present($rmaRequest->fresh('supplier:id,name', 'product:id,name', 'serial:id,serial_number', 'customer:id,name')),
        ]);
    }

    private function nextNumber(): string
    {
        $base = 'RMA-'.now()->format('ymd');
        $n = 0;
        while (RmaRequest::where('rma_number', $n ? $base.'-'.$n : $base)->exists()) {
            $n++;
        }

        return $n ? $base.'-'.$n : $base;
    }

    private function present(RmaRequest $r): array
    {
        return [
            'id' => $r->id,
            'rma_number' => $r->rma_number,
            'supplier' => $r->relationLoaded('supplier') && $r->supplier ? ['id' => $r->supplier->id, 'name' => $r->supplier->name] : null,
            'product' => $r->relationLoaded('product') && $r->product ? ['id' => $r->product->id, 'name' => $r->product->name] : null,
            'serial' => $r->relationLoaded('serial') && $r->serial ? [
                'id' => $r->serial->id, 'serial_number' => $r->serial->serial_number,
                'imei1' => $r->serial->imei1, 'imei2' => $r->serial->imei2,
            ] : null,
            'customer' => $r->relationLoaded('customer') && $r->customer ? ['id' => $r->customer->id, 'name' => $r->customer->name] : null,
            'customer_name' => $r->customer_name,
            'customer_phone' => $r->customer_phone,
            'reason' => $r->reason,
            'claim_type' => $r->claim_type,
            'status' => $r->status,
            'supplier_rma_number' => $r->supplier_rma_number,
            'sent_at' => $r->sent_at?->toDateTimeString(),
            'resolved_at' => $r->resolved_at?->toDateTimeString(),
            'resolution_notes' => $r->resolution_notes,
            'created_at' => $r->created_at,
        ];
    }
}
