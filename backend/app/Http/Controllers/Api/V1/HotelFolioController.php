<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\HotelFolio;
use App\Models\HotelFolioItem;
use App\Models\HotelReservation;
use App\Models\PosOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Hotel folio: the guest's running bill. Room service, restaurant orders,
 * laundry, minibar and extra services are posted as line items; the final bill
 * adjusts the advance and records the settlement (incl. split payment).
 */
class HotelFolioController extends Controller
{
    /**
     * The folio summary (room charge + extras by category + advance + balance).
     */
    public function show(HotelReservation $hotelReservation)
    {
        $folio = $this->folioFor($hotelReservation);

        return response()->json([
            'success' => true,
            'message' => 'Folio summary',
            'data' => $this->present($folio->fresh('items'), $hotelReservation),
        ]);
    }

    /**
     * Post a charge to the folio (room service / laundry / minibar / extra).
     */
    public function postItem(Request $request, HotelReservation $hotelReservation)
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(HotelFolioItem::CATEGORIES)],
            'description' => 'required|string|max:255',
            'quantity' => 'nullable|numeric|gt:0',
            'rate' => 'required|numeric|min:0',
            'source_order_id' => 'nullable|integer|exists:pos_orders,id',
        ]);

        $folio = $this->folioFor($hotelReservation);
        $qty = (float) ($data['quantity'] ?? 1);
        $rate = (float) $data['rate'];

        $item = HotelFolioItem::create([
            'folio_id' => $folio->id,
            'category' => $data['category'],
            'description' => $data['description'],
            'quantity' => $qty,
            'rate' => $rate,
            'amount' => round($qty * $rate, 2),
            'source_order_id' => $data['source_order_id'] ?? null,
            'posted_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Charge posted to the folio',
            'data' => $this->present($folio->fresh('items'), $hotelReservation),
        ], 201);
    }

    /**
     * Charge an existing restaurant/POS order to the room ("charge to room").
     * The order is linked by its id; the full order total is posted.
     */
    public function chargeToRoom(Request $request, HotelReservation $hotelReservation)
    {
        $data = $request->validate(['order_id' => 'required|integer|exists:pos_orders,id']);
        $order = PosOrder::with('items')->findOrFail($data['order_id']);

        $folio = $this->folioFor($hotelReservation);

        // Idempotent: never post the same order twice.
        $already = HotelFolioItem::where('folio_id', $folio->id)->where('source_order_id', $order->id)->exists();
        if ($already) {
            throw ValidationException::withMessages([
                'order_id' => 'This order is already charged to the room.',
            ]);
        }

        $item = HotelFolioItem::create([
            'folio_id' => $folio->id,
            'category' => 'restaurant',
            'description' => 'Order '.$order->order_number.' ('.$order->items()->count().' item(s))',
            'quantity' => 1,
            'rate' => (float) $order->total,
            'amount' => (float) $order->total,
            'source_order_id' => $order->id,
            'posted_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Order charged to the room',
            'data' => $this->present($folio->fresh('items'), $hotelReservation),
        ], 201);
    }

    /**
     * Final bill: settle the balance (grand total − advance) with an optional
     * split payment. Marks the folio paid and returns the printable summary.
     * Idempotency-safe: an already-settled folio is refused, and the payment
     * total must exactly match the balance due.
     */
    public function settle(Request $request, HotelReservation $hotelReservation)
    {
        $data = $request->validate([
            'payments' => 'required|array|min:1',
            'payments.*.method_code' => 'required|string|max:50',
            'payments.*.amount' => 'required|numeric|gt:0',
        ]);

        $result = DB::transaction(function () use ($data, $hotelReservation) {
            // Lock the reservation + folio so two concurrent settlements cannot
            // both record a payment for the same bill.
            $reservation = HotelReservation::whereKey($hotelReservation->id)->lockForUpdate()->firstOrFail();
            $folio = $this->folioFor($reservation);

            if ($folio->status === 'paid') {
                throw ValidationException::withMessages([
                    'payments' => 'This folio has already been settled.',
                ]);
            }

            $grandTotal = $folio->grandTotal();
            $advance = (float) $reservation->advance_paid;
            $balanceDue = round($grandTotal - $advance, 2);

            $paidSum = round(collect($data['payments'])->sum('amount'), 2);
            if (abs($paidSum - $balanceDue) > 0.01) {
                throw ValidationException::withMessages([
                    'payments' => "The payment split must total the balance due ({$balanceDue}); got {$paidSum}.",
                ]);
            }

            $folio->update(['status' => 'paid']);

            return [
                'summary' => $this->present($folio->fresh('items'), $reservation),
                'settlement' => [
                    'grand_total' => $grandTotal,
                    'advance_applied' => $advance,
                    'balance_due' => $balanceDue,
                    'payments' => collect($data['payments'])->map(fn ($p) => ['method' => $p['method_code'], 'amount' => round((float) $p['amount'], 2)]),
                ],
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Folio settled',
            'data' => $result,
        ]);
    }

    /**
     * Printable invoice data (same summary, with the settlement fields).
     */
    public function invoice(HotelReservation $hotelReservation)
    {
        $folio = $this->folioFor($hotelReservation);

        return response()->json([
            'success' => true,
            'message' => 'Invoice',
            'data' => [
                'summary' => $this->present($folio->fresh('items'), $hotelReservation),
                'advance_applied' => (float) $hotelReservation->advance_paid,
                'balance_due' => round($folio->grandTotal() - (float) $hotelReservation->advance_paid, 2),
            ],
        ]);
    }

    // ---- Helpers ------------------------------------------------------------

    /**
     * The reservation's folio, created lazily with the room charge if missing.
     */
    private function folioFor(HotelReservation $r): HotelFolio
    {
        if ($r->relationLoaded('folio') && $r->folio) {
            return $r->folio;
        }
        if ($r->folio) {
            return $r->folio;
        }

        $checkIn = \Carbon\Carbon::parse($r->check_in);
        $checkOut = $r->check_out ? \Carbon\Carbon::parse($r->check_out) : now();
        $nights = max(1, (int) $checkIn->diffInDays($checkOut));

        try {
            return HotelFolio::create([
                'reservation_id' => $r->id,
                'room_id' => $r->room_id,
                'guest_name' => $r->guest_name,
                'check_in' => $r->check_in,
                'check_out' => $r->check_out,
                'nights' => $nights,
                'rate' => (float) $r->rate,
                // Full stay bill: room charge + extra-bed/person charges + tax.
                'amount' => $r->stayAmount(),
                'status' => 'open',
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // Lost the create race (the unique index on reservation_id caught a
            // concurrent request) — return the folio the other request made.
            return $r->fresh()->folio ?? HotelFolio::where('reservation_id', $r->id)->firstOrFail();
        }
    }

    private function present(HotelFolio $folio, HotelReservation $r): array
    {
        $byCategory = $folio->relationLoaded('items')
            ? $folio->items->groupBy('category')->map(fn ($g) => round($g->sum('amount'), 2))
            : collect();
        // The stay bill itemized: base room charge + extra-bed/person charges +
        // tax. The folio amount holds the full total; the breakdown lets the
        // bill show what is the room, the extras and the tax.
        $breakdown = $r->stayBreakdown();

        return [
            'id' => $folio->id,
            'reservation_id' => $folio->reservation_id,
            'room' => ['id' => $r->room_id, 'number' => $r->room?->number, 'type' => $r->room?->type],
            'guest_name' => $folio->guest_name,
            'guest_phone' => $r->guest_phone,
            'check_in' => $folio->check_in?->toDateString(),
            'check_out' => $folio->check_out?->toDateString(),
            'nights' => $folio->nights,
            'rate' => $folio->rate,
            'room_charge' => $breakdown['room_charge'],
            'extra_charges' => $breakdown['extra_charges'],
            'tax_amount' => $breakdown['tax_amount'],
            'items' => $folio->relationLoaded('items') ? $folio->items->map(fn ($i) => [
                'id' => $i->id, 'category' => $i->category, 'description' => $i->description,
                'quantity' => $i->quantity, 'rate' => $i->rate, 'amount' => $i->amount,
                'source_order_id' => $i->source_order_id,
            ]) : [],
            'extras_by_category' => $byCategory,
            'extras_total' => $folio->relationLoaded('items') ? $folio->extrasTotal() : 0,
            'grand_total' => $folio->relationLoaded('items') ? $folio->grandTotal() : (float) $folio->amount,
            'advance_paid' => (float) $r->advance_paid,
            'balance_due' => round($folio->grandTotal() - (float) $r->advance_paid, 2),
            'status' => $folio->status,
        ];
    }
}
