<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringEvent;
use App\Models\CateringEventContract;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Client contract per event (one row, upsert). Captures the contract number,
 * terms and signature so the booking has a paper trail.
 */
class CateringContractController extends Controller
{
    use GuardsBusinessType;

    public function show(CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        $contract = $cateringEvent->contract;

        return response()->json(['success' => true, 'data' => $contract ? $this->present($contract) : null]);
    }

    public function upsert(Request $request, CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        $data = $request->validate([
            'contract_no' => 'nullable|string|max:60',
            'terms' => 'nullable|string|max:10000',
            'status' => ['nullable', Rule::in(CateringEventContract::STATUSES)],
            'signed_at' => 'nullable|date',
            'signed_by' => 'nullable|string|max:150',
            'notes' => 'nullable|string|max:500',
        ]);

        // Signing without an explicit timestamp stamps "now".
        if (($data['status'] ?? null) === 'signed' && empty($data['signed_at'])) {
            $data['signed_at'] = now();
        }

        $contract = CateringEventContract::updateOrCreate(
            ['catering_event_id' => $cateringEvent->id],
            $data
        );

        return response()->json(['success' => true, 'message' => 'Contract saved', 'data' => $this->present($contract)]);
    }

    private function present(CateringEventContract $c): array
    {
        return [
            'id' => $c->id,
            'catering_event_id' => $c->catering_event_id,
            'contract_no' => $c->contract_no,
            'terms' => $c->terms,
            'status' => $c->status,
            'signed_at' => $c->signed_at?->toISOString(),
            'signed_by' => $c->signed_by,
            'notes' => $c->notes,
        ];
    }
}
