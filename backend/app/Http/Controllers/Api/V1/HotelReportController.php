<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\HotelFolio;
use App\Models\HotelGuest;
use App\Models\HotelReservation;
use App\Models\HotelRoom;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class HotelReportController extends Controller
{
    /**
     * Occupancy rate over a date range (per day + overall).
     */
    public function occupancy(Request $request)
    {
        [$from, $to] = $this->range($request);
        $totalRooms = HotelRoom::where('is_active', true)->count();

        $days = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $occupied = HotelReservation::whereIn('status', ['reserved', 'checked_in'])
                ->where('check_in', '<=', $d->toDateString())
                ->where(function ($q) use ($d) {
                    $q->whereNull('check_out')->orWhere('check_out', '>', $d->toDateString());
                })
                ->distinct('room_id')
                ->count('room_id');

            $days[] = [
                'date' => $d->toDateString(),
                'occupied_rooms' => $occupied,
                'occupancy_rate' => $totalRooms > 0 ? round($occupied / $totalRooms * 100, 1) : 0,
            ];
        }

        return response()->json([
            'success' => true,
            'message' => 'Occupancy report',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'total_rooms' => $totalRooms,
                'days' => $days,
                'avg_occupancy' => count($days) > 0 ? round(collect($days)->avg('occupancy_rate'), 1) : 0,
            ],
        ]);
    }

    /**
     * Revenue per room from folios (room charge + extras).
     */
    public function revenuePerRoom(Request $request)
    {
        [$from, $to] = $this->range($request);

        $folios = HotelFolio::with('room:id,number,type', 'items')
            ->whereBetween('check_out', [$from, $to])
            ->get()
            ->groupBy('room_id');

        $rows = $folios->map(function ($g, $roomId) {
            $first = $g->first();
            $roomCharge = round($g->sum('amount'), 2);
            $extras = round($g->sum(fn ($f) => $f->relationLoaded('items') ? $f->extrasTotal() : 0), 2);

            return [
                'room_id' => $roomId,
                'room' => $first->room ? ['number' => $first->room->number, 'type' => $first->room->type] : null,
                'stays' => $g->count(),
                'room_charge' => $roomCharge,
                'extras' => $extras,
                'total_revenue' => round($roomCharge + $extras, 2),
            ];
        })->values()->sortByDesc('total_revenue')->values();

        return response()->json([
            'success' => true,
            'message' => 'Revenue per room',
            'data' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'rows' => $rows],
        ]);
    }

    /**
     * Guest list with stay history (count + total spent).
     */
    public function guestList(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);
        $paginator = HotelGuest::withCount('reservations')
            ->where(\App\Models\Setting::activeBusinessScope())
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', '%'.$request->string('q').'%')->orWhere('phone', 'like', '%'.$request->string('q').'%')))
            ->latest()
            ->paginate($per)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Guest list',
            'data' => [
                'items' => collect($paginator->items())->map(fn ($g) => [
                    'id' => $g->id, 'name' => $g->name, 'phone' => $g->phone, 'email' => $g->email,
                    'id_type' => $g->id_type, 'id_number' => $g->id_number,
                    'stays' => $g->reservations_count,
                    'last_stay' => $g->reservations()->latest('check_in')->value('check_in')?->toDateString(),
                ]),
                'meta' => ['current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()],
            ],
        ]);
    }

    /**
     * Daily arrivals and departures for a date.
     */
    public function arrivalsDepartures(Request $request)
    {
        $date = $request->input('date') ? \Carbon\Carbon::parse($request->input('date')) : now();

        $arrivals = HotelReservation::with('room:id,number')->whereDate('check_in', $date->toDateString())
            ->whereNotIn('status', ['cancelled', 'no_show'])->get();
        $departures = HotelReservation::with('room:id,number')->whereDate('check_out', $date->toDateString())
            ->whereNotIn('status', ['cancelled'])->get();

        $present = fn ($r) => [
            'id' => $r->id, 'guest_name' => $r->guest_name, 'guest_phone' => $r->guest_phone,
            'room' => $r->room ? ['number' => $r->room->number, 'floor' => $r->room->floor] : null,
            'check_in' => $r->check_in?->toDateString(), 'check_out' => $r->check_out?->toDateString(),
            'status' => $r->status,
        ];

        return response()->json([
            'success' => true,
            'message' => 'Daily arrivals/departures',
            'data' => [
                'date' => $date->toDateString(),
                'arrivals' => $arrivals->map($present)->values(),
                'departures' => $departures->map($present)->values(),
                'totals' => ['arrivals' => $arrivals->count(), 'departures' => $departures->count()],
            ],
        ]);
    }

    /**
     * Average Daily Rate (ADR) + Revenue per Available Room (RevPAR) over a range.
     *
     * ADR = room revenue / occupied room-nights. RevPAR = room revenue /
     * available room-nights (active rooms × nights in range). Both are standard
     * hotel KPIs; a summary row plus a per-day breakdown is returned.
     */
    public function adrRevpar(Request $request)
    {
        [$from, $to] = $this->range($request);
        $totalRooms = HotelRoom::where('is_active', true)->count();
        $nights = max(1, (int) $from->diffInDays($to) + 1);

        $days = [];
        $totalRoomRevenue = 0.0;
        $totalRoomNights = 0;
        $availableNights = $totalRooms * $nights;

        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $date = $d->toDateString();
            // Historical room-nights: every reservation whose stay covers the
            // date, regardless of its current status (a checked-out booking
            // still occupied the room for the nights it was booked).
            $occupiedNights = HotelReservation::whereNotIn('status', ['cancelled', 'no_show'])
                ->whereDate('check_in', '<=', $date)
                ->where(function ($q) use ($date) {
                    $q->whereNull('check_out')->orWhereDate('check_out', '>', $date);
                })
                ->distinct('room_id')->count('room_id');

            $dayRevenue = (float) HotelFolio::with('items')->whereDate('check_out', $date)->get()->sum('amount');
            $totalRoomRevenue += $dayRevenue;
            $totalRoomNights += $occupiedNights;

            $days[] = [
                'date' => $date,
                'occupied_nights' => $occupiedNights,
                'room_revenue' => round($dayRevenue, 2),
                'adr' => $occupiedNights > 0 ? round($dayRevenue / $occupiedNights, 2) : 0,
                'revpar' => $totalRooms > 0 ? round($dayRevenue / $totalRooms, 2) : 0,
            ];
        }

        return response()->json([
            'success' => true,
            'message' => 'ADR / RevPAR report',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'total_rooms' => $totalRooms,
                'nights' => $nights,
                'occupied_nights' => $totalRoomNights,
                'available_nights' => $availableNights,
                'room_revenue' => round($totalRoomRevenue, 2),
                'adr' => $totalRoomNights > 0 ? round($totalRoomRevenue / $totalRoomNights, 2) : 0,
                'revpar' => $availableNights > 0 ? round($totalRoomRevenue / $availableNights, 2) : 0,
                'occupancy_rate' => $availableNights > 0 ? round($totalRoomNights / $availableNights * 100, 1) : 0,
                'days' => $days,
            ],
        ]);
    }

    /**
     * Booking performance: counts by status, cancellation rate and revenue
     * potential over a range. The channel field is null in this codebase (no
     * booking-channel integration), so the breakdown is by status instead.
     */
    public function bookingPerformance(Request $request)
    {
        [$from, $to] = $this->range($request);

        $query = HotelReservation::whereDate('check_in', '>=', $from)->whereDate('check_in', '<=', $to);
        $total = (clone $query)->count();

        $byStatus = (clone $query)->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status')->toArray();
        $cancelled = $byStatus['cancelled'] ?? 0;
        $noShows = $byStatus['no_show'] ?? 0;

        $arrivals = HotelReservation::whereDate('check_in', '>=', $from)->whereDate('check_in', '<=', $to)
            ->whereNotIn('status', ['cancelled', 'no_show'])->count();

        $roomRevenue = (float) HotelFolio::with('items')->whereBetween('check_out', [$from, $to])->get()->sum('amount');
        $extrasRevenue = (float) HotelFolio::with('items')->whereBetween('check_out', [$from, $to])->get()->sum(fn ($f) => $f->extrasTotal());

        return response()->json([
            'success' => true,
            'message' => 'Booking performance',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'total_bookings' => $total,
                'arrivals' => $arrivals,
                'by_status' => $byStatus,
                'cancellation_rate' => $total > 0 ? round(($cancelled + $noShows) / $total * 100, 1) : 0,
                'revenue' => round($roomRevenue + $extrasRevenue, 2),
            ],
        ]);
    }

    /**
     * Booking-channel mix: how bookings and revenue split across channels
     * (direct, phone, walk-in, OTA) over a date range.
     */
    public function channelMix(Request $request)
    {
        [$from, $to] = $this->range($request);

        $counts = HotelReservation::whereDate('check_in', '>=', $from)->whereDate('check_in', '<=', $to)
            ->selectRaw('booking_channel, count(*) as bookings')
            ->groupBy('booking_channel')
            ->pluck('bookings', 'booking_channel')
            ->toArray();

        $revenue = HotelFolio::with('items', 'reservation:id,booking_channel')
            ->whereBetween('check_out', [$from, $to])
            ->get()
            ->groupBy(fn ($f) => $f->reservation?->booking_channel ?? 'direct')
            ->map(fn ($g) => round($g->sum(fn ($f) => $f->grandTotal()), 2))
            ->toArray();

        $totalBookings = array_sum($counts);
        $totalRevenue = round(array_sum($revenue), 2);

        $channels = array_values(array_unique(array_merge(array_keys($counts), array_keys($revenue))));
        $rows = collect($channels)->map(function ($ch) use ($counts, $revenue, $totalBookings, $totalRevenue) {
            $bookings = $counts[$ch] ?? 0;
            $rev = $revenue[$ch] ?? 0;
            return [
                'channel' => $ch,
                'bookings' => $bookings,
                'revenue' => $rev,
                'booking_share' => $totalBookings > 0 ? round($bookings / $totalBookings * 100, 1) : 0,
                'revenue_share' => $totalRevenue > 0 ? round($rev / $totalRevenue * 100, 1) : 0,
            ];
        })->sortByDesc('bookings')->values();

        return response()->json([
            'success' => true,
            'message' => 'Channel mix',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'total_bookings' => $totalBookings,
                'total_revenue' => $totalRevenue,
                'rows' => $rows,
            ],
        ]);
    }

    /**
     * Outstanding (unpaid) folios with their current balances.
     */
    public function outstandingFolios(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $folios = HotelFolio::with('items', 'reservation:id,guest_name,advance_paid', 'room:id,number')
            ->where('status', 'open')
            ->get()
            ->map(function ($f) {
                return [
                    'id' => $f->id,
                    'reservation_id' => $f->reservation_id,
                    'guest_name' => $f->guest_name,
                    'room' => $f->room ? ['number' => $f->room->number] : null,
                    'check_in' => $f->check_in?->toDateString(),
                    'check_out' => $f->check_out?->toDateString(),
                    'grand_total' => $f->grandTotal(),
                    'advance_paid' => (float) ($f->reservation?->advance_paid ?? 0),
                    'balance_due' => round($f->grandTotal() - (float) ($f->reservation?->advance_paid ?? 0), 2),
                ];
            })
            ->sortByDesc('balance_due')
            ->values();

        $totalOutstanding = round($folios->sum('balance_due'), 2);

        return response()->json([
            'success' => true,
            'message' => 'Outstanding folios',
            'data' => [
                'count' => $folios->count(),
                'total_outstanding' => $totalOutstanding,
                'rows' => $folios->take($per)->values(),
            ],
        ]);
    }

    /**
     * Housekeeping performance: tasks by status and per-assignee throughput.
     */
    public function housekeepingPerformance(Request $request)
    {
        [$from, $to] = $this->range($request);

        $tasks = \App\Models\HotelHousekeepingTask::with('assignee:id,name')
            ->whereBetween('created_at', [$from, $to])
            ->get();

        $byStatus = $tasks->groupBy('status')->map(fn ($g) => $g->count())->toArray();
        $byAssignee = $tasks->filter(fn ($t) => $t->assignee)
            ->groupBy('assigned_to')
            ->map(fn ($g) => [
                'name' => $g->first()->assignee->name,
                'total' => $g->count(),
                'done' => $g->where('status', 'done')->count(),
            ])
            ->values();

        $done = $tasks->where('status', 'done')->count();

        return response()->json([
            'success' => true,
            'message' => 'Housekeeping performance',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'total_tasks' => $tasks->count(),
                'done' => $done,
                'completion_rate' => $tasks->count() > 0 ? round($done / $tasks->count() * 100, 1) : 0,
                'by_status' => $byStatus,
                'by_assignee' => $byAssignee,
            ],
        ]);
    }

    /**
     * Cancellation report: cancelled and no-show bookings over a range.
     */
    public function cancellations(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = HotelReservation::with('room:id,number')
            ->whereIn('status', ['cancelled', 'no_show'])
            ->whereDate('check_in', '>=', $from)
            ->whereDate('check_in', '<=', $to)
            ->latest('check_in')
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'guest_name' => $r->guest_name,
                'guest_phone' => $r->guest_phone,
                'room' => $r->room ? ['number' => $r->room->number] : null,
                'check_in' => $r->check_in?->toDateString(),
                'check_out' => $r->check_out?->toDateString(),
                'status' => $r->status,
                'cancel_reason' => $r->cancel_reason,
                'cancelled_at' => $r->cancelled_at,
                'cancellation_fee' => $r->cancellation_fee,
                'advance_paid' => $r->advance_paid,
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Cancellation report',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'count' => $rows->count(),
                'rows' => $rows,
            ],
        ]);
    }

    private function range(Request $request): array
    {
        $from = $request->input('from') ? \Carbon\Carbon::parse($request->input('from'))->startOfDay() : now()->startOfMonth();
        $to = $request->input('to') ? \Carbon\Carbon::parse($request->input('to'))->endOfDay() : now()->endOfDay();

        return [$from, $to];
    }
}
