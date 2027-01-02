<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringEvent;
use App\Models\CateringPayment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Catering payment ledger — advances, installments and final settlements, each
 * with its own receipt number. Every row is scoped through its parent event's
 * `business_type`. Recording a payment raises the event's `advance_paid`
 * (capped at the event total, matching the existing advance endpoint); deleting
 * a row reverses that.
 */
class CateringPaymentController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $query = CateringPayment::with('creator:id,name');

        if ($request->filled('catering_event_id')) {
            $event = CateringEvent::findOrFail($request->integer('catering_event_id'));
            $this->assertInActiveBusiness($event);
            $query->where('catering_event_id', $event->id);
        }

        $items = $query->latest('paid_at')->get()->map(fn ($p) => $this->present($p));

        return response()->json(['success' => true, 'data' => $items]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'catering_event_id' => 'required|integer|exists:catering_events,id',
            'amount' => 'required|numeric|gt:0',
            'method' => ['nullable', Rule::in(CateringPayment::METHODS)],
            'reference' => 'nullable|string|max:100',
            'note' => 'nullable|string|max:255',
            'paid_at' => 'nullable|date',
        ]);

        $event = CateringEvent::findOrFail($data['catering_event_id']);
        $this->assertInActiveBusiness($event);

        // A terminal event can no longer take a payment.
        if (in_array($event->status, ['completed', 'cancelled'], true)) {
            throw ValidationException::withMessages([
                'status' => "Cannot record a payment on a {$event->status} event.",
            ]);
        }

        try {
            $payment = DB::transaction(function () use ($data, $event, $request) {
                $locked = CateringEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();

                $payment = CateringPayment::create([
                    'catering_event_id' => $locked->id,
                    'amount' => round((float) $data['amount'], 2),
                    'method' => $data['method'] ?? 'cash',
                    'reference' => $data['reference'] ?? null,
                    'note' => $data['note'] ?? null,
                    'receipt_no' => 'CP-'.now()->format('ymdHis').'-'.strtoupper(substr(md5(uniqid('', true)), 0, 6)),
                    'paid_at' => $data['paid_at'] ?? now(),
                    'created_by' => $request->user()->id,
                ]);

                $newPaid = min((float) $locked->total, (float) $locked->advance_paid + (float) $payment->amount);
                $locked->update(['advance_paid' => $newPaid]);

                return $payment;
            });
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Payment recorded', 'data' => $this->present($payment->load('creator:id,name'))], 201);
    }

    public function destroy(CateringPayment $cateringPayment)
    {
        $this->assertInActiveBusiness($cateringPayment->event);

        DB::transaction(function () use ($cateringPayment) {
            $event = CateringEvent::whereKey($cateringPayment->catering_event_id)->lockForUpdate()->firstOrFail();

            $cateringPayment->delete();

            // Reverse the recognized advance (never below zero).
            $newPaid = max(0, (float) $event->advance_paid - (float) $cateringPayment->amount);
            $event->update(['advance_paid' => $newPaid]);
        });

        return response()->json(['success' => true, 'message' => 'Payment removed']);
    }

    private function present(CateringPayment $p): array
    {
        return [
            'id' => $p->id,
            'catering_event_id' => $p->catering_event_id,
            'amount' => (float) $p->amount,
            'method' => $p->method,
            'reference' => $p->reference,
            'note' => $p->note,
            'receipt_no' => $p->receipt_no,
            'paid_at' => $p->paid_at?->toISOString(),
            'created_by' => $p->created_by,
            'creator_name' => $p->creator?->name,
        ];
    }
}
