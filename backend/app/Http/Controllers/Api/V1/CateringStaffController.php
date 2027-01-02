<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringEvent;
use App\Models\CateringStaffAssignment;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Staff assignments for a catering event (cook / waiter / helper) with the
 * agreed charge and amount paid out so far. Every row is scoped through its
 * parent event's `business_type`.
 */
class CateringStaffController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $query = CateringStaffAssignment::with('staff:id,name');

        if ($request->filled('catering_event_id')) {
            $event = CateringEvent::findOrFail($request->integer('catering_event_id'));
            $this->assertInActiveBusiness($event);
            $query->where('catering_event_id', $event->id);
        }

        $items = $query->latest()->get()->map(fn ($s) => $this->present($s));

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'catering_event_id' => 'required|integer|exists:catering_events,id',
            'user_id' => 'nullable|integer|exists:users,id',
            'staff_role' => ['required', Rule::in(CateringStaffAssignment::ROLES)],
            'charge' => 'nullable|numeric|min:0',
            'paid' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:255',
        ]);

        $event = CateringEvent::findOrFail($data['catering_event_id']);
        $this->assertInActiveBusiness($event);

        $assignment = CateringStaffAssignment::create($data);

        return response()->json(['success' => true, 'message' => 'Staff assigned', 'data' => $this->present($assignment->load('staff:id,name'))], 201);
    }

    public function update(Request $request, CateringStaffAssignment $cateringStaffAssignment)
    {
        $this->assertInActiveBusiness($cateringStaffAssignment->event);

        $data = $request->validate([
            'user_id' => 'nullable|integer|exists:users,id',
            'staff_role' => ['sometimes', 'required', Rule::in(CateringStaffAssignment::ROLES)],
            'charge' => 'nullable|numeric|min:0',
            'paid' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:255',
        ]);

        $cateringStaffAssignment->update($data);

        return response()->json(['success' => true, 'message' => 'Staff assignment updated', 'data' => $this->present($cateringStaffAssignment->fresh('staff:id,name'))]);
    }

    public function destroy(CateringStaffAssignment $cateringStaffAssignment)
    {
        $this->assertInActiveBusiness($cateringStaffAssignment->event);

        $cateringStaffAssignment->delete();

        return response()->json(['success' => true, 'message' => 'Staff assignment removed']);
    }

    private function present(CateringStaffAssignment $s): array
    {
        return [
            'id' => $s->id,
            'catering_event_id' => $s->catering_event_id,
            'user_id' => $s->user_id,
            'staff_name' => $s->staff?->name,
            'staff_role' => $s->staff_role,
            'charge' => (float) $s->charge,
            'paid' => (float) $s->paid,
            'balance' => round((float) $s->charge - (float) $s->paid, 2),
            'notes' => $s->notes,
            'created_at' => $s->created_at?->toISOString(),
        ];
    }
}
