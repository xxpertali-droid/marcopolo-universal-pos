<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\ProductSerial;
use App\Models\Setting;
use App\Models\Warranty;
use App\Models\WarrantyClaim;
use App\Services\Electronics\DeviceLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Warranty claim management: raise a claim against a warranty / device, list,
 * approve / reject / resolve and close claims.
 */
class ElectronicsWarrantyController extends Controller
{
    use GuardsBusinessType;

    public function __construct(private readonly DeviceLifecycleService $lifecycle)
    {
    }

    public function claims(Request $request)
    {
        $query = WarrantyClaim::with('product:id,name,sku', 'serial:id,serial_number,imei1,imei2', 'customer:id,name,phone', 'warranty:id,start_date,end_date,status')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type');
            });

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('claim_number', 'like', "%{$term}%")
                  ->orWhere('customer_name', 'like', "%{$term}%")
                  ->orWhere('customer_phone', 'like', "%{$term}%")
                  ->orWhereHas('serial', fn ($s) => $s->where('serial_number', 'like', "%{$term}%")
                      ->orWhere('imei1', 'like', "%{$term}%")->orWhere('imei2', 'like', "%{$term}%"));
            });
        }

        return response()->json([
            'success' => true,
            'message' => 'Warranty claims retrieved',
            'data' => $query->latest()->limit(300)->get()->map(fn ($c) => $this->present($c))->values(),
        ]);
    }

    /**
     * Raise a warranty claim. Either link an existing warranty or identify the
     * device by serial / IMEI and let the service resolve the active warranty.
     */
    public function storeClaim(Request $request)
    {
        $data = $request->validate([
            'warranty_id' => 'nullable|integer|exists:warranties,id',
            'serial_id' => 'nullable|integer|exists:product_serials,id',
            'serial_number' => 'nullable|string|max:80',
            'imei' => 'nullable|string|max:20',
            'customer_name' => 'required|string|max:150',
            'customer_phone' => 'nullable|string|max:30',
            'issue' => 'required|string|max:2000',
        ]);

        $warranty = null;
        if (! empty($data['warranty_id'])) {
            $warranty = Warranty::find($data['warranty_id']);
        }

        $serial = null;
        if (! empty($data['serial_id'])) {
            $serial = ProductSerial::find($data['serial_id']);
        } elseif (! empty($data['imei']) || ! empty($data['serial_number'])) {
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
            if (! $warranty) {
                $warranty = Warranty::where('serial_id', $serial->id)->latest()->first();
            }
        }

        if (! $warranty && $serial) {
            return response()->json([
                'success' => false,
                'message' => 'No warranty is registered for this device.',
            ], 422);
        }

        $claim = WarrantyClaim::create([
            'claim_number' => $this->nextClaimNumber(),
            'warranty_id' => $warranty?->id,
            'serial_id' => $serial?->id ?? $warranty?->serial_id,
            'product_id' => $serial?->product_id ?? $warranty?->product_id,
            'customer_id' => $warranty?->customer_id,
            'customer_name' => $data['customer_name'],
            'customer_phone' => $data['customer_phone'] ?? $warranty?->customer_phone,
            'issue' => $data['issue'],
            'status' => WarrantyClaim::OPEN,
            'claim_date' => now()->toDateString(),
            'business_type' => Setting::activeBusinessType(),
            'created_by' => $request->user()?->id,
        ]);

        if ($warranty && $warranty->status === Warranty::ACTIVE) {
            $warranty->update(['status' => Warranty::CLAIMED, 'claim_reason' => $data['issue']]);
        }

        if ($claim->serial_id) {
            $device = ProductSerial::find($claim->serial_id);
            if ($device) {
                $this->lifecycle->record(
                    $device,
                    'warranty_claimed',
                    $data['issue'],
                    ['claim_id' => $claim->id, 'claim_number' => $claim->claim_number],
                    $request->user()?->id
                );
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Warranty claim created',
            'data' => $this->present($claim->load('product:id,name', 'serial:id,serial_number', 'customer:id,name')),
        ], 201);
    }

    public function updateClaimStatus(Request $request, WarrantyClaim $warrantyClaim)
    {
        $this->assertInActiveBusiness($warrantyClaim);
        $data = $request->validate([
            'status' => ['required', Rule::in(WarrantyClaim::STATUSES)],
            'resolution' => 'nullable|string|max:2000',
        ]);

        $updates = ['status' => $data['status']];
        if (! empty($data['resolution'])) {
            $updates['resolution'] = $data['resolution'];
        }
        if (in_array($data['status'], [WarrantyClaim::RESOLVED, WarrantyClaim::CLOSED, WarrantyClaim::REJECTED], true)) {
            $updates['resolved_at'] = now();
        }

        $warrantyClaim->update($updates);

        if ($warrantyClaim->serial_id) {
            $device = ProductSerial::find($warrantyClaim->serial_id);
            if ($device) {
                $this->lifecycle->record(
                    $device,
                    'warranty_claim_status',
                    'Claim '.$warrantyClaim->claim_number.' → '.$data['status'],
                    ['claim_id' => $warrantyClaim->id, 'status' => $data['status']],
                    $request->user()?->id
                );
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Warranty claim updated',
            'data' => $this->present($warrantyClaim->fresh('product:id,name', 'serial:id,serial_number', 'customer:id,name')),
        ]);
    }

    private function nextClaimNumber(): string
    {
        $base = 'WCL-'.now()->format('ymd');
        $n = 0;
        while (WarrantyClaim::where('claim_number', $n ? $base.'-'.$n : $base)->exists()) {
            $n++;
        }

        return $n ? $base.'-'.$n : $base;
    }

    private function present(WarrantyClaim $c): array
    {
        return [
            'id' => $c->id,
            'claim_number' => $c->claim_number,
            'warranty_id' => $c->warranty_id,
            'product' => $c->relationLoaded('product') && $c->product ? ['id' => $c->product->id, 'name' => $c->product->name] : null,
            'serial' => $c->relationLoaded('serial') && $c->serial ? [
                'id' => $c->serial->id,
                'serial_number' => $c->serial->serial_number,
                'imei1' => $c->serial->imei1,
                'imei2' => $c->serial->imei2,
            ] : null,
            'customer' => $c->relationLoaded('customer') && $c->customer ? ['id' => $c->customer->id, 'name' => $c->customer->name] : null,
            'customer_name' => $c->customer_name,
            'customer_phone' => $c->customer_phone,
            'issue' => $c->issue,
            'status' => $c->status,
            'resolution' => $c->resolution,
            'claim_date' => $c->claim_date?->toDateString(),
            'resolved_at' => $c->resolved_at?->toDateTimeString(),
            'created_at' => $c->created_at,
        ];
    }
}
