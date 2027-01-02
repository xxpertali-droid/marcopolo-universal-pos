<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\HotelFolio;
use App\Models\HotelNightAudit;
use App\Models\HotelReservation;
use App\Models\HotelRoom;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Hotel night audit — the PMS daily close.
 *
 * For a business date the audit snapshots occupancy, arrivals/departures/
 * no-shows, the day's room + extras revenue, payments collected and any
 * outstanding (unpaid) folio balances, then computes ADR and RevPAR.
 *
 * The audit is idempotent per date (unique business_date): re-running the same
 * date updates the snapshot and never double-posts charges. It is a read-only
 * close report plus the date-close marker — it does not touch reservations,
 * folios or room state.
 */
class HotelNightAuditController extends Controller
{
    /**
     * List audits (newest first), optionally for one business date.
     */
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $query = HotelNightAudit::with('opener:id,name', 'closer:id,name')
            ->when($request->filled('from'), fn ($q) => $q->whereDate('business_date', '>=', $request->input('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('business_date', '<=', $request->input('to')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->orderByDesc('business_date');

        if ($request->boolean('all')) {
            $rows = $query->limit(100)->get();

            return response()->json([
                'success' => true,
                'message' => 'Night audits retrieved',
                'data' => ['items' => $rows->map(fn ($a) => $this->present($a)), 'meta' => ['total' => $rows->count()]],
            ]);
        }

        $paginator = $query->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Night audits retrieved',
            'data' => [
                'items' => collect($paginator->items())->map(fn ($a) => $this->present($a)),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    /**
     * The audit for one business date (or the latest).
     */
    public function show(Request $request)
    {
        $audit = $request->filled('business_date')
            ? HotelNightAudit::whereDate('business_date', $request->input('business_date'))->first()
            : HotelNightAudit::latest('business_date')->first();

        if (! $audit) {
            return response()->json([
                'success' => true,
                'message' => 'No audit for this date yet',
                'data' => null,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Night audit retrieved',
            'data' => $this->present($audit->load('opener:id,name', 'closer:id,name')),
        ]);
    }

    /**
     * Run (or re-run) the audit for a business date. Idempotent per date:
     * a first run creates the audit as open; a second run for the same date
     * updates the snapshot in place. Closing the day is a separate action.
     */
    public function run(Request $request)
    {
        $data = $request->validate([
            'business_date' => 'required|date',
            'notes' => 'nullable|string|max:1000',
        ]);

        $date = \Carbon\Carbon::parse($data['business_date'])->toDateString();

        $audit = DB::transaction(function () use ($date, $data, $request) {
            $metrics = $this->metrics($date);

            $audit = HotelNightAudit::updateOrCreate(
                ['business_date' => $date],
                array_merge($metrics, [
                    'opened_by' => $request->user()->id,
                    'opened_at' => now(),
                    'notes' => $data['notes'] ?? null,
                ])
            );

            return $audit;
        });

        return response()->json([
            'success' => true,
            'message' => 'Night audit run for '.$date,
            'data' => $this->present($audit->fresh()->load('opener:id,name', 'closer:id,name')),
        ], 201);
    }

    /**
     * Close the day's audit. Refuses to close a date that still has checked-in
     * guests (a closed day must be fully reconciled), unless forced.
     */
    public function close(Request $request, HotelNightAudit $hotelNightAudit)
    {
        $data = $request->validate(['force' => 'nullable|boolean']);

        if ($hotelNightAudit->status === 'closed') {
            return response()->json([
                'success' => true,
                'message' => 'This day is already closed',
                'data' => $this->present($hotelNightAudit->fresh()->load('opener:id,name', 'closer:id,name')),
            ]);
        }

        $activeGuests = HotelReservation::where('status', 'checked_in')
            ->whereDate('check_in', '<=', $hotelNightAudit->business_date->toDateString())
            ->where(function ($q) use ($hotelNightAudit) {
                $q->whereNull('check_out')->orWhereDate('check_out', '>', $hotelNightAudit->business_date->toDateString());
            })
            ->count();

        if ($activeGuests > 0 && ! ($data['force'] ?? false)) {
            return response()->json([
                'success' => false,
                'message' => "Cannot close: {$activeGuests} guest(s) are still checked in for this date. Check them out first or force the close.",
                'data' => ['active_guests' => $activeGuests],
            ], 422);
        }

        // Recompute the snapshot so a forced close reflects the latest state,
        // then mark it closed.
        $metrics = $this->metrics($hotelNightAudit->business_date->toDateString());
        $hotelNightAudit->update(array_merge($metrics, [
            'status' => 'closed',
            'closed_by' => $request->user()->id,
            'closed_at' => now(),
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Night audit closed',
            'data' => $this->present($hotelNightAudit->fresh()->load('opener:id,name', 'closer:id,name')),
        ]);
    }

    /**
     * Reopen a closed day (undo). The date's audit returns to open so the
     * close can be re-run after corrections.
     */
    public function reopen(HotelNightAudit $hotelNightAudit)
    {
        $hotelNightAudit->update([
            'status' => 'open',
            'closed_by' => null,
            'closed_at' => null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Night audit reopened',
            'data' => $this->present($hotelNightAudit->fresh()->load('opener:id,name', 'closer:id,name')),
        ]);
    }

    // ---- Helpers ------------------------------------------------------------

    /**
     * Compute the close metrics for one business date.
     *
     * Occupancy counts distinct rooms held by a live reservation (checked-in or
     * reserved on the date). Revenue is taken from folios whose stay ended on
     * the date (the guest's bill), split into room charge and posted extras.
     * Outstanding is the unpaid balance across all folios still open.
     */
    private function metrics(string $date): array
    {
        $totalRooms = HotelRoom::where('is_active', true)->count();
        $occupiedRooms = HotelReservation::whereIn('status', ['checked_in', 'reserved'])
            ->whereDate('check_in', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('check_out')->orWhereDate('check_out', '>', $date);
            })
            ->distinct('room_id')
            ->count('room_id');

        $arrivals = HotelReservation::whereDate('check_in', $date)
            ->whereNotIn('status', ['cancelled', 'no_show'])->count();
        $departures = HotelReservation::whereDate('check_out', $date)
            ->whereNotIn('status', ['cancelled'])->count();
        $noShows = HotelReservation::where('status', 'no_show')->whereDate('check_in', $date)->count();
        $checkedIn = HotelReservation::where('status', 'checked_in')
            ->whereDate('check_in', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('check_out')->orWhereDate('check_out', '>', $date);
            })
            ->count();

        $roomRevenue = 0.0;
        $extrasRevenue = 0.0;
        $paymentsTotal = 0.0;

        HotelFolio::with('items')->whereDate('check_out', $date)->get()->each(function ($folio) use (&$roomRevenue, &$extrasRevenue, &$paymentsTotal) {
            $roomRevenue += (float) $folio->amount;
            $extrasRevenue += (float) $folio->extrasTotal();
            if ($folio->status === 'paid') {
                $paymentsTotal += (float) $folio->grandTotal();
            }
        });

        $totalRevenue = round($roomRevenue + $extrasRevenue, 2);
        $outstanding = round((float) HotelFolio::where('status', 'open')->get()->sum(fn ($f) => $f->grandTotal()), 2);

        $adr = $occupiedRooms > 0 ? round($roomRevenue / $occupiedRooms, 2) : 0;
        $revpar = $totalRooms > 0 ? round($roomRevenue / $totalRooms, 2) : 0;
        $occupancyRate = $totalRooms > 0 ? round($occupiedRooms / $totalRooms * 100, 1) : 0;

        return [
            'total_rooms' => $totalRooms,
            'occupied_rooms' => $occupiedRooms,
            'occupancy_rate' => $occupancyRate,
            'arrivals' => $arrivals,
            'departures' => $departures,
            'no_shows' => $noShows,
            'checked_in' => $checkedIn,
            'room_revenue' => round($roomRevenue, 2),
            'extras_revenue' => $extrasRevenue,
            'total_revenue' => $totalRevenue,
            'payments_total' => round($paymentsTotal, 2),
            'outstanding_total' => $outstanding,
            'adr' => $adr,
            'revpar' => $revpar,
        ];
    }

    private function present(HotelNightAudit $a): array
    {
        return [
            'id' => $a->id,
            'business_date' => $a->business_date?->toDateString(),
            'status' => $a->status,
            'opened_by' => $a->relationLoaded('opener') && $a->opener ? ['id' => $a->opener->id, 'name' => $a->opener->name] : null,
            'closed_by' => $a->relationLoaded('closer') && $a->closer ? ['id' => $a->closer->id, 'name' => $a->closer->name] : null,
            'opened_at' => $a->opened_at,
            'closed_at' => $a->closed_at,
            'total_rooms' => $a->total_rooms,
            'occupied_rooms' => $a->occupied_rooms,
            'occupancy_rate' => $a->occupancy_rate,
            'arrivals' => $a->arrivals,
            'departures' => $a->departures,
            'no_shows' => $a->no_shows,
            'checked_in' => $a->checked_in,
            'room_revenue' => $a->room_revenue,
            'extras_revenue' => $a->extras_revenue,
            'total_revenue' => $a->total_revenue,
            'payments_total' => $a->payments_total,
            'outstanding_total' => $a->outstanding_total,
            'adr' => $a->adr,
            'revpar' => $a->revpar,
            'notes' => $a->notes,
            'created_at' => $a->created_at,
            'updated_at' => $a->updated_at,
        ];
    }
}
