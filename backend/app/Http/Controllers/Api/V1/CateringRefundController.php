<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringEvent;
use App\Models\CateringEventRefund;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Event refunds — an approved/paid refund reduces the event's recognised
 * revenue and reverses the recognised advance (never below zero).
 */
class CateringRefundController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $query = CateringEventRefund::query()
            ->when($request->filled('catering_event_id'), function ($q) use ($request) {
                $event = CateringEvent::findOrFail($request->integer('catering_event_id'));
                $this->assertInActiveBusiness($event);
                $q->where('catering_event_id', $event->id);
            })
            ->when(! $request->filled('catering_event_id'), function ($q) {
                $q->whereHas('event', fn ($e) => $e->where(\App\Models\Setting::activeBusinessScope()));
            })
            ->orderByDesc('created_at');

        return response()->json(['success' => true, 'data' => $query->limit(200)->get()->map(fn ($r) => $this->present($r))->values()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'catering_event_id' => 'required|integer|exists:catering_events,id',
            'amount' => 'required|numeric|gt:0',
            'reason' => 'nullable|string|max:255',
            'method' => 'nullable|string|max:30',
            'status' => ['nullable', Rule::in(CateringEventRefund::STATUSES)],
            'notes' => 'nullable|string|max:255',
        ]);

        $event = CateringEvent::findOrFail($data['catering_event_id']);
        $this->assertInActiveBusiness($event);

        $status = $data['status'] ?? 'approved';
        $recognised = in_array($status, ['approved', 'paid'], true);

        try {
            $refund = DB::transaction(function () use ($data, $event, $status, $recognised, $request) {
                $locked = CateringEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();

                if ($recognised && (float) $data['amount'] > (float) $locked->advance_paid) {
                    throw ValidationException::withMessages([
                        'amount' => 'Refund cannot exceed the amount received ('.$locked->advance_paid.').',
                    ]);
                }

                $refund = CateringEventRefund::create([
                    'catering_event_id' => $locked->id,
                    'amount' => round((float) $data['amount'], 2),
                    'reason' => $data['reason'] ?? null,
                    'method' => $data['method'] ?? 'cash',
                    'status' => $status,
                    'refunded_at' => $recognised ? now() : null,
                    'created_by' => $request->user()?->id,
                    'notes' => $data['notes'] ?? null,
                ]);

                if ($recognised) {
                    $locked->update(['advance_paid' => max(0, round((float) $locked->advance_paid - (float) $refund->amount, 2))]);
                }

                return $refund;
            });
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Refund recorded', 'data' => $this->present($refund)], 201);
    }

    public function update(Request $request, CateringEventRefund $cateringEventRefund)
    {
        $this->assertInActiveBusiness($cateringEventRefund->event);

        $data = $request->validate([
            'status' => ['required', Rule::in(CateringEventRefund::STATUSES)],
        ]);

        $wasRecognised = in_array($cateringEventRefund->status, ['approved', 'paid'], true);
        $nowRecognised = in_array($data['status'], ['approved', 'paid'], true);

        if ($wasRecognised !== $nowRecognised) {
            DB::transaction(function () use ($cateringEventRefund, $data, $wasRecognised) {
                $event = CateringEvent::whereKey($cateringEventRefund->catering_event_id)->lockForUpdate()->firstOrFail();
                $delta = $wasRecognised ? (float) $cateringEventRefund->amount : -(float) $cateringEventRefund->amount;
                $event->update(['advance_paid' => max(0, round((float) $event->advance_paid - $delta, 2))]);
                $cateringEventRefund->update([
                    'status' => $data['status'],
                    'refunded_at' => $nowRecognised ? now() : null,
                ]);
            });
        } else {
            $cateringEventRefund->update(['status' => $data['status']]);
        }

        return response()->json(['success' => true, 'message' => 'Refund updated', 'data' => $this->present($cateringEventRefund->fresh())]);
    }

    public function destroy(CateringEventRefund $cateringEventRefund)
    {
        $this->assertInActiveBusiness($cateringEventRefund->event);

        DB::transaction(function () use ($cateringEventRefund) {
            if (in_array($cateringEventRefund->status, ['approved', 'paid'], true)) {
                $event = CateringEvent::whereKey($cateringEventRefund->catering_event_id)->lockForUpdate()->firstOrFail();
                $event->update(['advance_paid' => round((float) $event->advance_paid + (float) $cateringEventRefund->amount, 2)]);
            }
            $cateringEventRefund->delete();
        });

        return response()->json(['success' => true, 'message' => 'Refund removed']);
    }

    private function present(CateringEventRefund $r): array
    {
        return [
            'id' => $r->id,
            'catering_event_id' => $r->catering_event_id,
            'amount' => (float) $r->amount,
            'reason' => $r->reason,
            'method' => $r->method,
            'status' => $r->status,
            'refunded_at' => $r->refunded_at?->toISOString(),
            'notes' => $r->notes,
            'created_at' => $r->created_at?->toISOString(),
        ];
    }
}
