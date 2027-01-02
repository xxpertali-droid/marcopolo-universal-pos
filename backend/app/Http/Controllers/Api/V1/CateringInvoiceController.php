<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CateringEvent;
use App\Models\CateringEventInvoice;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Event invoicing — issue an invoice for an event, record payments against it
 * and void it. Invoice numbers are collision-resistant.
 */
class CateringInvoiceController extends Controller
{
    use GuardsBusinessType;

    public function index(Request $request)
    {
        $query = CateringEventInvoice::query()
            ->when($request->filled('catering_event_id'), function ($q) use ($request) {
                $event = CateringEvent::findOrFail($request->integer('catering_event_id'));
                $this->assertInActiveBusiness($event);
                $q->where('catering_event_id', $event->id);
            })
            ->when(! $request->filled('catering_event_id'), function ($q) {
                $q->whereHas('event', fn ($e) => $e->where(\App\Models\Setting::activeBusinessScope()));
            })
            ->orderByDesc('created_at');

        return response()->json([
            'success' => true,
            'data' => $query->limit(200)->get()->map(fn ($i) => $this->present($i))->values(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'catering_event_id' => 'required|integer|exists:catering_events,id',
            'amount' => 'nullable|numeric|min:0',
            'due_date' => 'nullable|date',
            'items' => 'nullable|array',
            'notes' => 'nullable|string|max:500',
        ]);

        $event = CateringEvent::findOrFail($data['catering_event_id']);
        $this->assertInActiveBusiness($event);

        $amount = array_key_exists('amount', $data) && $data['amount'] !== null
            ? (float) $data['amount']
            : round(max(0, (float) $event->total - $event->refundTotal()), 2);

        $items = $data['items'] ?? $this->defaultItems($event);

        $invoice = CateringEventInvoice::create([
            'catering_event_id' => $event->id,
            'invoice_no' => 'CI-'.now()->format('ymdHis').'-'.strtoupper(substr(md5(uniqid('', true)), 0, 6)),
            'amount' => $amount,
            'paid_amount' => min($amount, (float) $event->advance_paid),
            'status' => (float) $event->advance_paid >= $amount && $amount > 0 ? 'paid' : 'issued',
            'issued_at' => now()->toDateString(),
            'due_date' => $data['due_date'] ?? null,
            'items' => $items,
            'notes' => $data['notes'] ?? null,
            'created_by' => $request->user()?->id,
        ]);

        return response()->json(['success' => true, 'message' => 'Invoice issued', 'data' => $this->present($invoice)], 201);
    }

    public function markPaid(Request $request, CateringEventInvoice $cateringEventInvoice)
    {
        $this->assertInActiveBusiness($cateringEventInvoice->event);

        $data = $request->validate(['amount' => 'nullable|numeric|min:0']);

        if ($cateringEventInvoice->status === 'void') {
            throw ValidationException::withMessages(['status' => 'A void invoice cannot be marked paid.']);
        }

        $add = $data['amount'] ?? $cateringEventInvoice->balance();
        $paid = round(min((float) $cateringEventInvoice->amount, (float) $cateringEventInvoice->paid_amount + (float) $add), 2);

        $cateringEventInvoice->update([
            'paid_amount' => $paid,
            'status' => $paid >= (float) $cateringEventInvoice->amount ? 'paid' : 'issued',
        ]);

        return response()->json(['success' => true, 'message' => 'Invoice payment recorded', 'data' => $this->present($cateringEventInvoice->fresh())]);
    }

    public function void(CateringEventInvoice $cateringEventInvoice)
    {
        $this->assertInActiveBusiness($cateringEventInvoice->event);

        $cateringEventInvoice->update(['status' => 'void']);

        return response()->json(['success' => true, 'message' => 'Invoice voided', 'data' => $this->present($cateringEventInvoice->fresh())]);
    }

    public function destroy(CateringEventInvoice $cateringEventInvoice)
    {
        $this->assertInActiveBusiness($cateringEventInvoice->event);

        if ($cateringEventInvoice->status === 'paid') {
            return response()->json(['success' => false, 'message' => 'A paid invoice cannot be deleted — void it instead.'], 422);
        }

        $cateringEventInvoice->delete();

        return response()->json(['success' => true, 'message' => 'Invoice removed']);
    }

    private function defaultItems(CateringEvent $event): array
    {
        $items = [];
        foreach ((array) ($event->menu ?? []) as $line) {
            $items[] = [
                'description' => $line['name'] ?? 'Item',
                'quantity' => (float) ($line['quantity'] ?? 1),
                'unit_price' => (float) ($line['unit_price'] ?? 0),
            ];
        }
        foreach ((array) ($event->extra_items ?? []) as $extra) {
            $items[] = [
                'description' => $extra['description'] ?? 'Extra',
                'quantity' => 1,
                'unit_price' => (float) ($extra['amount'] ?? 0),
            ];
        }

        return $items;
    }

    private function present(CateringEventInvoice $i): array
    {
        return [
            'id' => $i->id,
            'catering_event_id' => $i->catering_event_id,
            'invoice_no' => $i->invoice_no,
            'amount' => (float) $i->amount,
            'paid_amount' => (float) $i->paid_amount,
            'balance' => $i->balance(),
            'status' => $i->status,
            'issued_at' => $i->issued_at?->toDateString(),
            'due_date' => $i->due_date?->toDateString(),
            'items' => $i->items ?? [],
            'notes' => $i->notes,
        ];
    }
}
