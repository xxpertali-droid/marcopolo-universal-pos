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

    private function range(Request $request): array
    {
        $from = $request->input('from') ? \Carbon\Carbon::parse($request->input('from'))->startOfDay() : now()->startOfMonth();
        $to = $request->input('to') ? \Carbon\Carbon::parse($request->input('to'))->endOfDay() : now()->endOfDay();

        return [$from, $to];
    }
}
