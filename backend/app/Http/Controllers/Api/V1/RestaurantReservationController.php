<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\RestaurantReservation;
use App\Models\RestaurantTable;
use App\Services\RestaurantService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class RestaurantReservationController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;

    public function __construct(private RestaurantService $restaurant) {}
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $query = RestaurantReservation::with('table:id,name,code')
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('restaurant_reservations', 'business_type'),
                fn ($q) => $q->where(\App\Models\Setting::activeBusinessScope()))
            ->latest('reserved_at');

        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->has('table_id')) {
            $query->where('restaurant_table_id', $request->input('table_id'));
        }
        if ($request->has('date')) {
            // Filter by the calendar date of the reservation (YYYY-MM-DD).
            $query->whereDate('reserved_at', $request->input('date'));
        }

        $paginator = $query->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Reservations retrieved successfully',
            'data' => [
                'items' => collect($paginator->items())->map(fn ($r) => $this->present($r)),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    public function show(RestaurantReservation $restaurantReservation)
    {
        $this->assertInActiveBusiness($restaurantReservation);

        return response()->json([
            'success' => true,
            'message' => 'Reservation retrieved successfully',
            'data' => $this->present($restaurantReservation->load('table:id,name,code', 'creator:id,name')),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'restaurant_table_id' => 'required|exists:restaurant_tables,id',
            'guest_name' => 'required|string|max:150',
            'guest_phone' => 'nullable|string|max:40',
            'guests_count' => 'nullable|integer|min:1',
            'reserved_at' => 'required|date',
            'notes' => 'nullable|string|max:1000',
            'status' => 'nullable|in:'.implode(',', RestaurantReservation::STATUSES),
            'deposit_amount' => 'nullable|numeric|min:0',
            'deposit_paid' => 'nullable|boolean',
            'deposit_method' => 'nullable|string|max:30',
            'deposit_ref' => 'nullable|string|max:100',
        ]);

        $table = RestaurantTable::findOrFail($data['restaurant_table_id']);

        // Prevent double-booking a table at overlapping times.
        if ($this->restaurant->hasOverlappingReservation($table->id, $data['reserved_at'])) {
            return response()->json([
                'success' => false,
                'message' => 'Table "'.$table->name.'" is already reserved for a time overlapping this booking.',
                'errors' => ['reserved_at' => ['This table is already reserved at an overlapping time.']],
            ], 422);
        }

        // Reservation + table status change commit together.
        $reservation = DB::transaction(function () use ($data, $table, $request) {
            $reservation = RestaurantReservation::create([
                'restaurant_table_id' => $table->id,
                'guest_name' => $data['guest_name'],
                'guest_phone' => $data['guest_phone'] ?? null,
                'guests_count' => $data['guests_count'] ?? 1,
                'reserved_at' => $data['reserved_at'],
                'notes' => $data['notes'] ?? null,
                'status' => $data['status'] ?? 'reserved',
                'deposit_amount' => $data['deposit_amount'] ?? 0,
                'deposit_paid' => $data['deposit_paid'] ?? false,
                'deposit_method' => $data['deposit_method'] ?? null,
                'deposit_ref' => $data['deposit_ref'] ?? null,
                'created_by' => $request->user()->id,
                ...(\Illuminate\Support\Facades\Schema::hasColumn('restaurant_reservations', 'business_type') ? ['business_type' => \App\Models\Setting::activeBusinessType()] : []),
            ]);

            // A reservation that is due right now (or explicitly 'seated') marks the
            // table reserved so the floor grid reflects the booking immediately.
            if ($reservation->status === 'seated') {
                $table->update(['status' => 'occupied']);
            } elseif ($table->status === 'available') {
                $table->update(['status' => 'reserved']);
            }

            return $reservation;
        });

        return response()->json([
            'success' => true,
            'message' => 'Reservation created successfully',
            'data' => $this->present($reservation->load('table:id,name,code')),
        ], 201);
    }

    public function update(Request $request, RestaurantReservation $restaurantReservation)
    {
        $this->assertInActiveBusiness($restaurantReservation);

        $data = $request->validate([
            'restaurant_table_id' => 'required|exists:restaurant_tables,id',
            'guest_name' => 'required|string|max:150',
            'guest_phone' => 'nullable|string|max:40',
            'guests_count' => 'nullable|integer|min:1',
            'reserved_at' => 'required|date',
            'notes' => 'nullable|string|max:1000',
            'status' => 'nullable|in:'.implode(',', RestaurantReservation::STATUSES),
            'deposit_amount' => 'nullable|numeric|min:0',
            'deposit_paid' => 'nullable|boolean',
            'deposit_method' => 'nullable|string|max:30',
            'deposit_ref' => 'nullable|string|max:100',
        ]);

        $restaurantReservation->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Reservation updated successfully',
            'data' => $this->present($restaurantReservation->fresh()->load('table:id,name,code')),
        ]);
    }

    /**
     * Mark a reservation as seated: the guest arrived, the table becomes occupied.
     * Warns when seating collides with a reservation due within the next 30 min.
     */
    public function seat(RestaurantReservation $restaurantReservation)
    {
        $this->assertInActiveBusiness($restaurantReservation);

        DB::transaction(function () use ($restaurantReservation) {
            $restaurantReservation->update(['status' => 'seated']);
            $restaurantReservation->table()->update(['status' => 'occupied']);
        });

        $warning = null;
        if ($this->restaurant->seatingWithinThirtyMinutes($restaurantReservation->table)) {
            $warning = 'Another reservation is due on this table within 30 minutes — confirm with the guest before seating.';
        }

        return response()->json([
            'success' => true,
            'message' => 'Guest seated — table is now occupied',
            'data' => $this->present($restaurantReservation->fresh()->load('table:id,name,code')),
            'warning' => $warning,
        ]);
    }

    /**
     * Cancel a reservation (no-show or called off). Releases the table back to
     * available if it was only held by this reservation.
     */
    public function cancel(RestaurantReservation $restaurantReservation)
    {
        $this->assertInActiveBusiness($restaurantReservation);

        DB::transaction(function () use ($restaurantReservation) {
            $restaurantReservation->update(['status' => 'cancelled']);
            // If the table is still 'reserved' (no one actually seated) it can be
            // released; an occupied table (already seated) is left alone.
            $table = $restaurantReservation->table()->first();
            if ($table && $table->status === 'reserved') {
                $table->update(['status' => 'available']);
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Reservation cancelled',
            'data' => $this->present($restaurantReservation->fresh()->load('table:id,name,code')),
        ]);
    }

    /**
     * Mark a reservation a no-show: the guest never arrived. Releases the table
     * back to available if it was still only held (status 'reserved').
     */
    public function noShow(RestaurantReservation $restaurantReservation)
    {
        $this->assertInActiveBusiness($restaurantReservation);

        DB::transaction(function () use ($restaurantReservation) {
            $restaurantReservation->update(['status' => 'no_show']);
            $table = $restaurantReservation->table()->first();
            if ($table && $table->status === 'reserved') {
                $table->update(['status' => 'available']);
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Reservation marked no-show — table released',
            'data' => $this->present($restaurantReservation->fresh()->load('table:id,name,code')),
        ]);
    }

    /**
     * Record a reservation deposit payment. Marks the reservation's deposit as
     * paid and stores the method + reference (cash/card/transfer).
     */
    public function deposit(Request $request, RestaurantReservation $restaurantReservation)
    {
        $this->assertInActiveBusiness($restaurantReservation);

        $data = $request->validate([
            'amount' => 'required|numeric|min:0',
            'method' => 'nullable|string|max:30',
            'reference' => 'nullable|string|max:100',
        ]);

        $restaurantReservation->update([
            'deposit_amount' => $data['amount'],
            'deposit_paid' => true,
            'deposit_method' => $data['method'] ?? 'cash',
            'deposit_ref' => $data['reference'] ?? null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Deposit recorded',
            'data' => $this->present($restaurantReservation->fresh()->load('table:id,name,code')),
        ]);
    }

    public function destroy(RestaurantReservation $restaurantReservation)
    {
        $this->assertInActiveBusiness($restaurantReservation);

        $restaurantReservation->delete();

        return response()->json([
            'success' => true,
            'message' => 'Reservation deleted successfully',
        ]);
    }

    /**
     * Bulk reservation actions (admin, module-gated), scoped to the active
     * business type. Supported: delete, cancel (only still-reserved rows are
     * cancelled; seated/completed rows are skipped).
     */
    public function bulk(Request $request)
    {
        return $this->bulkAction($request, RestaurantReservation::query(), [
            'delete' => fn (Collection $rows) => $this->bulkDelete($rows),
            'cancel' => function (Collection $rows) {
                $cancelled = 0;
                $skipped = [];
                foreach ($rows as $row) {
                    if ($row->status !== 'reserved') {
                        $skipped[] = $row->id;
                        continue;
                    }
                    $row->update(['status' => 'cancelled']);
                    $cancelled++;
                }

                return ['processed' => $cancelled, 'skipped' => $skipped];
            },
        ], 'reservations');
    }

    private function present(RestaurantReservation $r): array
    {
        return [
            'id' => $r->id,
            'restaurant_table_id' => $r->restaurant_table_id,
            'table' => $r->table ? ['id' => $r->table->id, 'name' => $r->table->name, 'code' => $r->table->code] : null,
            'guest_name' => $r->guest_name,
            'guest_phone' => $r->guest_phone,
            'guests_count' => $r->guests_count,
            'reserved_at' => $r->reserved_at?->toIso8601String(),
            'notes' => $r->notes,
            'status' => $r->status,
            'deposit_amount' => $r->deposit_amount,
            'deposit_paid' => (bool) $r->deposit_paid,
            'deposit_method' => $r->deposit_method,
            'deposit_ref' => $r->deposit_ref,
            'created_by' => $r->created_by,
            'created_at' => $r->created_at,
            'updated_at' => $r->updated_at,
        ];
    }
}
