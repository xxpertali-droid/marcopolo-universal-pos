<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringEquipment;
use App\Models\CateringEquipmentIssue;
use App\Models\CateringEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Equipment issued to a catering event and its return state. Issuing draws
 * down the fleet's on-hand quantity; returning whole items puts them back and
 * records any missing / damaged so nothing is silently lost.
 */
class CateringEquipmentIssueController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $query = CateringEquipmentIssue::with('equipment:id,name,unit,type');

        if ($request->filled('catering_event_id')) {
            $event = CateringEvent::findOrFail($request->integer('catering_event_id'));
            $this->assertInActiveBusiness($event);
            $query->where('catering_event_id', $event->id);
        }

        $items = $query->latest()->get()->map(fn ($i) => $this->present($i));

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'catering_event_id' => 'required|integer|exists:catering_events,id',
            'catering_equipment_id' => 'required|integer|exists:catering_equipment,id',
            'quantity_issued' => 'required|integer|min:1',
            'rental_charge' => 'nullable|numeric|min:0',
            'issued_at' => 'nullable|date',
            'notes' => 'nullable|string|max:255',
        ]);

        $event = CateringEvent::findOrFail($data['catering_event_id']);
        $this->assertInActiveBusiness($event);

        try {
            $issue = DB::transaction(function () use ($data, $event) {
                $equipment = CateringEquipment::whereKey($data['catering_equipment_id'])->lockForUpdate()->firstOrFail();
                $this->assertInActiveBusiness($equipment);

                $qty = (int) $data['quantity_issued'];
                if ($qty > (int) $equipment->quantity) {
                    throw ValidationException::withMessages(['quantity_issued' => "Only {$equipment->quantity} {$equipment->unit} of {$equipment->name} available."]);
                }

                $equipment->decrement('quantity', $qty);

                return CateringEquipmentIssue::create([
                    'catering_event_id' => $event->id,
                    'catering_equipment_id' => $equipment->id,
                    'quantity_issued' => $qty,
                    'quantity_returned' => 0,
                    'quantity_missing' => 0,
                    'quantity_damaged' => 0,
                    'rental_charge' => $data['rental_charge'] ?? 0,
                    'issued_at' => $data['issued_at'] ?? now(),
                    'status' => 'issued',
                    'notes' => $data['notes'] ?? null,
                ]);
            });
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Equipment issued', 'data' => $this->present($issue->load('equipment:id,name,unit,type'))], 201);
    }

    /**
     * Record a (partial or full) return, including missing / damaged counts.
     * Whole items returned are added back to the fleet; missing/damaged are not.
     */
    public function update(Request $request, CateringEquipmentIssue $cateringEquipmentIssue)
    {
        $this->assertInActiveBusiness($cateringEquipmentIssue->event);

        $data = $request->validate([
            'quantity_returned' => 'nullable|integer|min:0',
            'quantity_missing' => 'nullable|integer|min:0',
            'quantity_damaged' => 'nullable|integer|min:0',
            'returned_at' => 'nullable|date',
            'notes' => 'nullable|string|max:255',
        ]);

        try {
            $issue = DB::transaction(function () use ($data, $cateringEquipmentIssue) {
                $equipment = CateringEquipment::whereKey($cateringEquipmentIssue->catering_equipment_id)->lockForUpdate()->firstOrFail();

                $issued = (int) $cateringEquipmentIssue->quantity_issued;
                $returned = (int) ($data['quantity_returned'] ?? $cateringEquipmentIssue->quantity_returned);
                $missing = (int) ($data['quantity_missing'] ?? $cateringEquipmentIssue->quantity_missing);
                $damaged = (int) ($data['quantity_damaged'] ?? $cateringEquipmentIssue->quantity_damaged);

                if ($returned + $missing + $damaged > $issued) {
                    throw ValidationException::withMessages(['quantity_returned' => 'Returned + missing + damaged cannot exceed the issued quantity.']);
                }

                $additionalReturned = max(0, $returned - (int) $cateringEquipmentIssue->quantity_returned);
                $equipment->increment('quantity', $additionalReturned);

                // An issue is closed once every issued unit is accounted for —
                // returned whole, or written off as missing/damaged.
                $accounted = $returned + $missing + $damaged;
                $status = $accounted >= $issued ? 'returned' : ($returned > 0 ? 'partial' : 'issued');

                $cateringEquipmentIssue->update([
                    'quantity_returned' => $returned,
                    'quantity_missing' => $missing,
                    'quantity_damaged' => $damaged,
                    'returned_at' => ($status === 'returned') ? ($data['returned_at'] ?? now()) : $cateringEquipmentIssue->returned_at,
                    'status' => $status,
                    'notes' => $data['notes'] ?? $cateringEquipmentIssue->notes,
                ]);

                return $cateringEquipmentIssue->fresh();
            });
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Equipment return recorded', 'data' => $this->present($issue->load('equipment:id,name,unit,type'))]);
    }

    public function destroy(CateringEquipmentIssue $cateringEquipmentIssue)
    {
        $this->assertInActiveBusiness($cateringEquipmentIssue->event);

        if ($cateringEquipmentIssue->outstanding() > 0) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete an issue that still has items outstanding — return them first.',
            ], 422);
        }

        $cateringEquipmentIssue->delete();

        return response()->json(['success' => true, 'message' => 'Issue record removed']);
    }

    private function present(CateringEquipmentIssue $i): array
    {
        return [
            'id' => $i->id,
            'catering_event_id' => $i->catering_event_id,
            'catering_equipment_id' => $i->catering_equipment_id,
            'equipment_name' => $i->equipment?->name,
            'equipment_type' => $i->equipment?->type,
            'unit' => $i->equipment?->unit,
            'quantity_issued' => (int) $i->quantity_issued,
            'quantity_returned' => (int) $i->quantity_returned,
            'quantity_missing' => (int) $i->quantity_missing,
            'quantity_damaged' => (int) $i->quantity_damaged,
            'rental_charge' => (float) $i->rental_charge,
            'outstanding' => $i->outstanding(),
            'issued_at' => $i->issued_at?->toISOString(),
            'returned_at' => $i->returned_at?->toISOString(),
            'status' => $i->status,
            'notes' => $i->notes,
        ];
    }
}
