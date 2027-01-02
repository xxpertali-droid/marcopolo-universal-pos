<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringEvent;
use App\Models\CateringEventMilestone;
use App\Models\CateringPayment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Payment milestones — schedule the advance / installments / final settlement.
 * Marking a milestone paid writes a payment-ledger row and raises the event's
 * advance_paid, so milestones stay reconciled with the payment ledger.
 */
class CateringMilestoneController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $query = CateringEventMilestone::query()
            ->when($request->filled('catering_event_id'), function ($q) use ($request) {
                $event = CateringEvent::findOrFail($request->integer('catering_event_id'));
                $this->assertInActiveBusiness($event);
                $q->where('catering_event_id', $event->id);
            })
            ->when(! $request->filled('catering_event_id'), function ($q) {
                $q->whereHas('event', fn ($e) => $e->where(\App\Models\Setting::activeBusinessScope()));
            })
            ->orderBy('due_date');

        return response()->json(['success' => true, 'data' => $query->get()->map(fn ($m) => $this->present($m))->values()]);
    }

    public function store(Request $request)
    {
        $data = $this->validateMilestone($request);
        $event = CateringEvent::findOrFail($data['catering_event_id']);
        $this->assertInActiveBusiness($event);

        if (! empty($data['percentage']) && empty($data['amount'])) {
            $data['amount'] = round((float) $event->total * (float) $data['percentage'] / 100, 2);
        }

        $milestone = CateringEventMilestone::create($data);

        return response()->json(['success' => true, 'message' => 'Milestone added', 'data' => $this->present($milestone)], 201);
    }

    public function update(Request $request, CateringEventMilestone $cateringMilestone)
    {
        $this->assertInActiveBusiness($cateringMilestone->event);

        $data = $request->validate([
            'label' => 'sometimes|required|string|max:120',
            'percentage' => 'nullable|numeric|min:0|max:100',
            'amount' => 'nullable|numeric|min:0',
            'due_date' => 'nullable|date',
            'status' => ['nullable', Rule::in(CateringEventMilestone::STATUSES)],
            'notes' => 'nullable|string|max:255',
        ]);

        $cateringMilestone->update($data);

        return response()->json(['success' => true, 'message' => 'Milestone updated', 'data' => $this->present($cateringMilestone->fresh())]);
    }

    public function destroy(CateringEventMilestone $cateringMilestone)
    {
        $this->assertInActiveBusiness($cateringMilestone->event);

        $cateringMilestone->delete();

        return response()->json(['success' => true, 'message' => 'Milestone removed']);
    }

    /**
     * Mark a milestone as paid: writes a payment ledger row and raises the
     * event's recognised advance (capped at the event total), matching the
     * existing payment behaviour. Idempotent — a paid milestone is returned
     * unchanged.
     */
    public function markPaid(Request $request, CateringEventMilestone $cateringMilestone)
    {
        $this->assertInActiveBusiness($cateringMilestone->event);

        $data = $request->validate([
            'method' => 'nullable|in:'.implode(',', CateringPayment::METHODS),
            'reference' => 'nullable|string|max:100',
        ]);

        if ($cateringMilestone->status === 'paid') {
            return response()->json(['success' => true, 'message' => 'Milestone already paid', 'data' => $this->present($cateringMilestone)]);
        }

        if (in_array($cateringMilestone->event->status, ['completed', 'cancelled'], true)) {
            throw ValidationException::withMessages(['status' => 'Cannot record a payment on a terminal event.']);
        }

        try {
            $milestone = DB::transaction(function () use ($cateringMilestone, $data, $request) {
                $event = CateringEvent::whereKey($cateringMilestone->catering_event_id)->lockForUpdate()->firstOrFail();

                $payment = CateringPayment::create([
                    'catering_event_id' => $event->id,
                    'amount' => round((float) $cateringMilestone->amount, 2),
                    'method' => $data['method'] ?? 'cash',
                    'reference' => $data['reference'] ?? null,
                    'note' => 'Milestone: '.$cateringMilestone->label,
                    'receipt_no' => 'CP-'.now()->format('ymdHis').'-'.strtoupper(substr(md5(uniqid('', true)), 0, 6)),
                    'paid_at' => now(),
                    'created_by' => $request->user()->id,
                ]);

                $newPaid = min((float) $event->total, (float) $event->advance_paid + (float) $payment->amount);
                $event->update(['advance_paid' => $newPaid]);

                $cateringMilestone->update([
                    'status' => 'paid',
                    'paid_at' => now(),
                    'payment_id' => $payment->id,
                ]);

                return $cateringMilestone->fresh();
            });
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Milestone paid', 'data' => $this->present($milestone)]);
    }

    private function validateMilestone(Request $request): array
    {
        return $request->validate([
            'catering_event_id' => 'required|integer|exists:catering_events,id',
            'label' => 'required|string|max:120',
            'percentage' => 'nullable|numeric|min:0|max:100',
            'amount' => 'nullable|numeric|min:0',
            'due_date' => 'nullable|date',
            'status' => ['nullable', Rule::in(CateringEventMilestone::STATUSES)],
            'notes' => 'nullable|string|max:255',
        ]);
    }

    private function present(CateringEventMilestone $m): array
    {
        return [
            'id' => $m->id,
            'catering_event_id' => $m->catering_event_id,
            'label' => $m->label,
            'percentage' => $m->percentage !== null ? (float) $m->percentage : null,
            'amount' => (float) $m->amount,
            'due_date' => $m->due_date?->toDateString(),
            'status' => $m->status,
            'paid_at' => $m->paid_at?->toISOString(),
            'payment_id' => $m->payment_id,
            'notes' => $m->notes,
        ];
    }
}
