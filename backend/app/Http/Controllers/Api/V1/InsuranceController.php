<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\InsuranceClaim;
use App\Models\InsuranceProvider;
use App\Models\PosOrder;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Pharmacy insurance billing: providers (insurers / TPAs) and claims raised
 * against a dispensed sale. A claim snapshots the split (provider share vs
 * patient copay) and is tracked through its lifecycle. Claims are financial
 * records — they never alter the order's paid amount by themselves.
 */
class InsuranceController extends Controller
{
    use GuardsBusinessType;

    // ------------------------------------------------------------------
    // Providers
    // ------------------------------------------------------------------
    public function providers(Request $request)
    {
        $rows = InsuranceProvider::query()
            ->where(Setting::activeBusinessScope())
            ->when($request->boolean('active_only'), fn ($q) => $q->where('is_active', true))
            ->orderBy('name')
            ->get();

        return $this->ok($rows, 'Insurance providers retrieved');
    }

    public function storeProvider(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:64',
            'contact_person' => 'nullable|string|max:120',
            'phone' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string|max:1000',
            'coverage_percent' => 'nullable|numeric|min:0|max:100',
            'is_active' => 'nullable|boolean',
        ]);
        $data['business_type'] = Setting::activeBusinessType();

        $provider = InsuranceProvider::create($data);

        return $this->ok($provider, 'Insurance provider created', 201);
    }

    public function updateProvider(Request $request, InsuranceProvider $provider)
    {
        $this->assertInActiveBusiness($provider);
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'nullable|string|max:64',
            'contact_person' => 'nullable|string|max:120',
            'phone' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:255',
            'address' => 'nullable|string|max:1000',
            'coverage_percent' => 'nullable|numeric|min:0|max:100',
            'is_active' => 'nullable|boolean',
        ]);

        $provider->update($data);

        return $this->ok($provider->fresh(), 'Insurance provider updated');
    }

    public function destroyProvider(InsuranceProvider $provider)
    {
        $this->assertInActiveBusiness($provider);

        if ($provider->claims()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete an insurance provider that still has claims.',
            ], 409);
        }

        $provider->delete();

        return $this->ok(null, 'Insurance provider deleted');
    }

    // ------------------------------------------------------------------
    // Claims
    // ------------------------------------------------------------------
    public function claims(Request $request)
    {
        $rows = InsuranceClaim::query()
            ->where(Setting::activeBusinessScope())
            ->with(['provider:id,name,code', 'order:id,order_number,total,status', 'patient:id,name'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('provider_id'), fn ($q) => $q->where('insurance_provider_id', (int) $request->input('provider_id')))
            ->latest()
            ->paginate(min(max((int) $request->input('per_page', 20), 1), 100))
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Insurance claims retrieved',
            'data' => [
                'items' => $rows->items(),
                'meta' => [
                    'current_page' => $rows->currentPage(),
                    'last_page' => $rows->lastPage(),
                    'per_page' => $rows->perPage(),
                    'total' => $rows->total(),
                ],
            ],
        ]);
    }

    public function storeClaim(Request $request)
    {
        $data = $request->validate([
            'insurance_provider_id' => 'required|integer|exists:insurance_providers,id',
            'pos_order_id' => 'nullable|integer|exists:pos_orders,id',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'patient_id' => 'nullable|integer|exists:patients,id',
            'policy_number' => 'nullable|string|max:80',
            'member_name' => 'nullable|string|max:255',
            'claim_amount' => 'nullable|numeric|min:0',
            'coverage_percent' => 'nullable|numeric|min:0|max:100',
            'notes' => 'nullable|string|max:2000',
        ]);

        $provider = InsuranceProvider::find($data['insurance_provider_id']);
        if (! $provider || ! $this->belongsToActiveBusiness($provider->business_type)) {
            return response()->json(['success' => false, 'message' => 'This insurance provider belongs to another business type.'], 422);
        }

        $order = null;
        if (! empty($data['pos_order_id'])) {
            $order = PosOrder::find($data['pos_order_id']);
            if (! $order || ! $this->belongsToActiveBusiness($order->business_type)) {
                return response()->json(['success' => false, 'message' => 'This order belongs to another business type.'], 422);
            }
        }

        // A linked patient profile must belong to the active business.
        if (! empty($data['patient_id'])) {
            $patientType = \App\Models\Patient::whereKey($data['patient_id'])->value('business_type');
            if (! $this->belongsToActiveBusiness($patientType)) {
                return response()->json(['success' => false, 'message' => 'This patient belongs to another business type.'], 422);
            }
        }

        $coverage = (float) ($data['coverage_percent'] ?? $provider->coverage_percent);
        $claimAmount = $data['claim_amount'] ?? ($order ? (float) $order->total : 0);
        $patientCopay = round($claimAmount * (1 - $coverage / 100), 2);

        $claim = DB::transaction(function () use ($data, $provider, $order, $claimAmount, $patientCopay, $request) {
            return InsuranceClaim::create([
                'claim_number' => 'CLM-'.now()->format('Ymd').'-'.strtoupper(substr(md5(uniqid('', true)), 0, 6)),
                'insurance_provider_id' => $provider->id,
                'pos_order_id' => $order?->id,
                'customer_id' => $data['customer_id'] ?? $order?->customer_id,
                'patient_id' => $data['patient_id'] ?? null,
                'policy_number' => $data['policy_number'] ?? null,
                'member_name' => $data['member_name'] ?? null,
                'claim_amount' => round((float) $claimAmount, 2),
                'approved_amount' => 0,
                'patient_copay' => $patientCopay,
                'status' => 'pending',
                'notes' => $data['notes'] ?? null,
                'business_type' => Setting::activeBusinessType(),
                'created_by' => $request->user()->id,
            ]);
        });

        return $this->ok($claim->load('provider:id,name'), 'Insurance claim created', 201);
    }

    public function updateClaim(Request $request, InsuranceClaim $claim)
    {
        $this->assertInActiveBusiness($claim);

        $data = $request->validate([
            'status' => 'required|in:'.implode(',', InsuranceClaim::STATUSES),
            'approved_amount' => 'nullable|numeric|min:0',
            'patient_copay' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:2000',
        ]);

        $claim->update([
            'status' => $data['status'],
            'approved_amount' => $data['approved_amount'] ?? $claim->approved_amount,
            'patient_copay' => $data['patient_copay'] ?? $claim->patient_copay,
            'notes' => $data['notes'] ?? $claim->notes,
        ]);

        return $this->ok($claim->fresh(), 'Insurance claim updated');
    }

    public function destroyClaim(InsuranceClaim $claim)
    {
        $this->assertInActiveBusiness($claim);
        $claim->delete();

        return $this->ok(null, 'Insurance claim deleted');
    }

    private function ok($data, string $message, int $status = 200)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $status);
    }
}
