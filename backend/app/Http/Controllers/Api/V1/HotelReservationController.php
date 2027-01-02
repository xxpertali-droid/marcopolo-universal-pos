<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\HotelFolio;
use App\Models\HotelGuest;
use App\Models\HotelHousekeepingTask;
use App\Models\HotelReservation;
use App\Models\HotelRoom;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HotelReservationController extends Controller
{
    use HandlesBulkActions;
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $paginator = HotelReservation::with('room:id,number', 'guest:id,name,phone', 'corporateAccount:id,name')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('booking_channel'), fn ($q) => $q->where('booking_channel', $request->input('booking_channel')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('check_in', '>=', $request->input('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('check_in', '<=', $request->input('to')))
            ->latest()
            ->paginate($per)
            ->withQueryString();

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

    public function show(HotelReservation $hotelReservation)
    {
        return response()->json([
            'success' => true,
            'message' => 'Reservation retrieved successfully',
            'data' => $this->present($hotelReservation->load('room:id,number', 'guest:id,name,phone', 'folio.items')),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateReservation($request);

        $reservation = DB::transaction(function () use ($data) {
            // Lock the room row so two concurrent requests cannot both pass the
            // overlap check and double-book the same room on the same dates.
            $room = HotelRoom::whereKey($data['room_id'])->lockForUpdate()->firstOrFail();
            $this->assertNoDoubleBooking($room->id, $data['check_in'], $data['check_out'], $data['status'] ?? 'reserved');

            // Rate resolution order: explicit rate → package price → seasonal/
            // dynamic rule engine → room base rate.
            $nights = max(1, (int) \Carbon\Carbon::parse($data['check_in'])->diffInDays(
                $data['check_out'] ? \Carbon\Carbon::parse($data['check_out']) : now()
            ));
            $package = isset($data['package_id'])
                ? \App\Models\HotelPackage::find($data['package_id'])
                : null;
            if (isset($data['rate']) && $data['rate'] !== null) {
                $rate = (float) $data['rate'];
            } elseif ($package) {
                $rate = $package->nightlyRate($nights);
            } else {
                $rate = app(\App\Services\HotelRateService::class)
                    ->reservationRate($room, $data['check_in'], null);
            }

            $reservation = HotelReservation::create([
                'room_id' => $room->id,
                'guest_id' => $data['guest_id'] ?? null,
                'corporate_account_id' => $data['corporate_account_id'] ?? null,
                'booking_channel' => $data['booking_channel'] ?? 'direct',
                'package_id' => $data['package_id'] ?? null,
                'guest_name' => $data['guest_name'],
                'guest_phone' => $data['guest_phone'] ?? null,
                'cnic_number' => $data['cnic_number'] ?? null,
                'guests_count' => $data['guests_count'] ?? 1,
                'extra_beds' => $data['extra_beds'] ?? 0,
                'check_in' => $data['check_in'],
                'check_out' => $data['check_out'],
                'rate' => $rate,
                'advance_paid' => $data['advance_paid'] ?? 0,
                'balance_due' => 0,
                'status' => $data['status'] ?? 'reserved',
            ]);
            $reservation->recomputeBalance();

            // A live booking reserves/occupies the room (unless it is maintenance).
            if (in_array($reservation->status, ['reserved', 'checked_in'], true)) {
                $this->syncRoomStatus($room);
            }

            return $reservation;
        });

        return response()->json([
            'success' => true,
            'message' => 'Reservation created successfully',
            'data' => $this->present($reservation->load('room:id,number', 'corporateAccount:id,name')),
        ], 201);
    }

    public function update(Request $request, HotelReservation $hotelReservation)
    {
        $data = $this->validateReservation($request, $hotelReservation);

        DB::transaction(function () use ($data, $hotelReservation) {
            $room = HotelRoom::whereKey($data['room_id'])->lockForUpdate()->firstOrFail();
            $this->assertNoDoubleBooking($room->id, $data['check_in'], $data['check_out'], $data['status'] ?? $hotelReservation->status, $hotelReservation->id);

            $oldRoomId = $hotelReservation->room_id;
            $hotelReservation->update($data);
            $hotelReservation->recomputeBalance();

            // If the guest moved rooms, release the old room.
            if ($oldRoomId && (int) $oldRoomId !== (int) $room->id) {
                $this->syncRoomStatus(HotelRoom::find($oldRoomId));
            }
            // Reflect the reservation's status on its (new) room.
            $this->syncRoomStatus($room);
        });

        return response()->json([
            'success' => true,
            'message' => 'Reservation updated successfully',
            'data' => $this->present($hotelReservation->fresh()->load('room:id,number')),
        ]);
    }

    public function destroy(HotelReservation $hotelReservation)
    {
        DB::transaction(function () use ($hotelReservation) {
            $roomId = $hotelReservation->room_id;
            $wasLive = in_array($hotelReservation->status, ['reserved', 'checked_in'], true);
            $hotelReservation->delete();
            // Free the room it was holding.
            if ($wasLive && $roomId) {
                $this->syncRoomStatus(HotelRoom::find($roomId));
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Reservation deleted successfully',
        ]);
    }

    /**
     * Bulk reservation actions (admin, module-gated). Reservations are
     * platform-level rows with no business_type column.
     * Supported: delete (frees the held room, like the single delete), cancel
     * (only reserved/checked_in rows are cancelled).
     */
    public function bulk(Request $request)
    {
        return $this->bulkAction($request, HotelReservation::query(), [
            'delete' => function (Collection $rows) {
                $deleted = 0;
                DB::transaction(function () use ($rows, &$deleted) {
                    foreach ($rows as $row) {
                        $roomId = $row->room_id;
                        $wasLive = in_array($row->status, ['reserved', 'checked_in'], true);
                        $row->delete();
                        if ($wasLive && $roomId) {
                            $this->syncRoomStatus(HotelRoom::find($roomId));
                        }
                        $deleted++;
                    }
                });

                return ['processed' => $deleted];
            },
            'cancel' => function (Collection $rows) {
                $cancelled = 0;
                $skipped = [];
                foreach ($rows as $row) {
                    if (! in_array($row->status, ['reserved', 'checked_in'], true)) {
                        $skipped[] = $row->id;
                        continue;
                    }
                    $row->update([
                        'status' => 'cancelled',
                        'cancelled_at' => now(),
                        'cancelled_by' => $this->currentUserId(),
                        'cancel_reason' => 'Bulk cancel',
                    ]);
                    $this->syncRoomStatus(HotelRoom::find($row->room_id));
                    $cancelled++;
                }

                return ['processed' => $cancelled, 'skipped' => $skipped];
            },
        ], 'reservations', null);
    }

    /**
     * Record an advance / final / refund payment on the reservation.
     */
    public function advance(Request $request, HotelReservation $hotelReservation)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|gt:0',
            'type' => ['nullable', Rule::in(['advance', 'final', 'refund'])],
        ]);

        if ($hotelReservation->status === 'cancelled') {
            throw ValidationException::withMessages(['amount' => 'A cancelled reservation cannot receive a payment.']);
        }

        $amount = (float) $data['amount'];
        DB::transaction(function () use ($data, $hotelReservation, $amount) {
            // Lock the row so concurrent advance/refund requests cannot race.
            $locked = HotelReservation::whereKey($hotelReservation->id)->lockForUpdate()->firstOrFail();

            if (($data['type'] ?? 'advance') === 'refund') {
                $locked->advance_paid = round(max(0, (float) $locked->advance_paid - $amount), 2);
            } else {
                $locked->advance_paid = round((float) $locked->advance_paid + $amount, 2);
            }
            $locked->recomputeBalance();
        });

        return response()->json([
            'success' => true,
            'message' => 'Payment recorded',
            'data' => $this->present($hotelReservation->fresh()->load('room:id,number')),
        ]);
    }

    /**
     * Cancel a reservation under its cancellation policy. Records who cancelled,
     * when, why and any cancellation fee. A cancelled booking frees the room.
     */
    public function cancel(Request $request, HotelReservation $hotelReservation)
    {
        $data = $request->validate([
            'reason' => 'nullable|string|max:200',
            'fee' => 'nullable|numeric|min:0',
        ]);

        DB::transaction(function () use ($data, $hotelReservation, $request) {
            $locked = HotelReservation::whereKey($hotelReservation->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'cancelled') {
                throw ValidationException::withMessages(['reason' => 'This reservation is already cancelled.']);
            }

            $locked->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_by' => $request->user()->id,
                'cancel_reason' => $data['reason'] ?? null,
                'cancellation_fee' => isset($data['fee']) ? round((float) $data['fee'], 2) : null,
            ]);
            $locked->recomputeBalance();
            $this->syncRoomStatus($locked->room);
        });

        return response()->json([
            'success' => true,
            'message' => 'Reservation cancelled',
            'data' => $this->present($hotelReservation->fresh()->load('room:id,number')),
        ]);
    }

    /**
     * Mark a reservation as a no-show (frees the room).
     */
    public function noShow(HotelReservation $hotelReservation)
    {
        DB::transaction(function () use ($hotelReservation) {
            $hotelReservation->update(['status' => 'no_show']);
            $this->syncRoomStatus($hotelReservation->room);
        });

        return response()->json([
            'success' => true,
            'message' => 'Reservation marked as no-show',
            'data' => $this->present($hotelReservation->fresh()->load('room:id,number')),
        ]);
    }

    /**
     * Change the guest's room (keeps the reservation, moves the booking).
     */
    public function changeRoom(Request $request, HotelReservation $hotelReservation)
    {
        $data = $request->validate(['room_id' => 'required|exists:hotel_rooms,id']);
        $newRoom = HotelRoom::findOrFail($data['room_id']);

        $this->assertNoDoubleBooking($newRoom->id, $hotelReservation->check_in, $hotelReservation->check_out, $hotelReservation->status, $hotelReservation->id);

        DB::transaction(function () use ($hotelReservation, $newRoom) {
            $oldRoom = $hotelReservation->room;
            $hotelReservation->update(['room_id' => $newRoom->id]);

            // The new room takes the reservation's state (a checked-in guest
            // occupies it; a reserved booking only reserves it).
            if ($newRoom->status !== 'maintenance') {
                $newRoom->update(['status' => $hotelReservation->status === 'checked_in' ? 'occupied' : 'reserved']);
            }
            if ($oldRoom) {
                $this->syncRoomStatus($oldRoom);
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Room changed',
            'data' => $this->present($hotelReservation->fresh()->load('room:id,number')),
        ]);
    }

    /**
     * Create (or find) a guest profile and link it to the reservation.
     */
    public function storeGuest(Request $request, HotelReservation $hotelReservation)
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'phone' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:150',
            'id_type' => 'nullable|string|max:20',
            'id_number' => 'nullable|string|max:40',
            'address' => 'nullable|string|max:500',
            'notes' => 'nullable|string|max:1000',
        ]);

        $guest = HotelGuest::create(array_merge($data, ['business_type' => \App\Models\Setting::activeBusinessType(), 'created_by' => $request->user()->id]));
        $hotelReservation->update([
            'guest_id' => $guest->id,
            'guest_name' => $data['name'],
            'guest_phone' => $data['phone'] ?? $hotelReservation->guest_phone,
            'cnic_number' => $data['id_number'] ?? $hotelReservation->cnic_number,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Guest profile created',
            'data' => ['guest' => $guest, 'reservation' => $this->present($hotelReservation->fresh()->load('room:id,number', 'guest'))],
        ], 201);
    }

    /**
     * Upload the guest's ID image. The image is sensitive PII, so it is kept
     * on the PRIVATE disk and served only through a short-lived signed URL
     * (see guestIdImage()).
     */
    public function uploadGuestId(Request $request, HotelReservation $hotelReservation)
    {
        $request->validate(['id_image' => 'required|image|mimes:jpeg,png,jpg,webp|max:5120']);

        if ($hotelReservation->id_image) {
            // Remove the previous file from either disk (legacy uploads were
            // stored on the public disk).
            Storage::disk('local')->delete($hotelReservation->id_image);
            Storage::disk('public')->delete($hotelReservation->id_image);
        }
        $path = $request->file('id_image')->store('hotel-guests', 'local');
        $hotelReservation->update(['id_image' => $path]);

        if ($hotelReservation->guest_id) {
            $hotelReservation->guest()->update(['id_image' => $path]);
        }

        return response()->json([
            'success' => true,
            'message' => 'ID image uploaded',
            'data' => ['id_image' => $hotelReservation->id_image, 'url' => $this->guestIdUrl($hotelReservation)],
        ]);
    }

    /**
     * Serve the guest's ID image via a short-lived signed URL (PII is never
     * exposed on the public disk). Falls back to the legacy public-disk path
     * for images uploaded before the move to private storage.
     */
    public function guestIdImage(Request $request, int $hotelReservation)
    {
        $reservation = HotelReservation::findOrFail($hotelReservation);
        $path = $reservation->id_image;
        abort_unless($path, 404);

        $disk = Storage::disk('local');
        if (! $disk->exists($path)) {
            $disk = Storage::disk('public');
            abort_unless($disk->exists($path), 404);
        }

        return $disk->response($path, null, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * A 15-minute signed URL for the guest ID image (the <img> tag cannot send
     * a bearer token, so the signature is the authorisation).
     */
    private function guestIdUrl(HotelReservation $reservation): ?string
    {
        if (! $reservation->id_image) {
            return null;
        }

        return URL::temporarySignedRoute(
            'hotel.guest.id.image',
            now()->addMinutes(15),
            ['hotelReservation' => $reservation->id]
        );
    }

    /**
     * Check-in: occupy the room, capture the guest.
     */
    public function checkIn(HotelReservation $hotelReservation)
    {
        DB::transaction(function () use ($hotelReservation) {
            $locked = HotelReservation::whereKey($hotelReservation->id)->lockForUpdate()->firstOrFail();
            $locked->update(['status' => 'checked_in']);
            $this->syncRoomStatus($locked->room);
        });

        return response()->json([
            'success' => true,
            'message' => 'Guest checked in',
            'data' => $this->present($hotelReservation->fresh()->load('room:id,number')),
        ]);
    }

    /**
     * Check-out: compute the stay + extras, finalize the folio, free the room.
     */
    public function checkOut(Request $request, HotelReservation $hotelReservation)
    {
        $data = $request->validate([
            'check_out' => 'nullable|date|after_or_equal:check_in',
            'checkout_type' => ['nullable', Rule::in(['early', 'on_time', 'late'])],
        ]);

        $checkOut = isset($data['check_out'])
            ? \Carbon\Carbon::parse($data['check_out'])
            : ($hotelReservation->check_out ? \Carbon\Carbon::parse($hotelReservation->check_out) : now());
        $checkIn = \Carbon\Carbon::parse($hotelReservation->check_in);
        $nights = max(1, (int) $checkIn->diffInDays($checkOut));
        $rate = (float) $hotelReservation->rate;
        $room = $hotelReservation->room;

        $folio = DB::transaction(function () use ($hotelReservation, $checkOut, $nights, $rate, $room, $data) {
            $locked = HotelReservation::whereKey($hotelReservation->id)->lockForUpdate()->firstOrFail();
            $locked->update([
                'status' => 'checked_out',
                'check_out' => $checkOut->toDateString(),
            ]);
            $locked->recomputeBalance();

            // A checked-out guest frees the room to cleaning.
            $room = $locked->room;
            if ($room && $room->status !== 'maintenance') {
                $room->update(['status' => 'cleaning']);
            }

            $roomCharge = round($nights * $rate, 2);
            // Bill the full stay: room charge + extra-bed/person charges + tax
            // (see HotelReservation::stayBreakdown). The base rate/nights are
            // kept on the folio so the bill can be itemized.
            $breakdown = $locked->stayBreakdown();
            $folio = HotelFolio::updateOrCreate(
                ['reservation_id' => $locked->id],
                [
                    'room_id' => $locked->room_id,
                    'guest_name' => $locked->guest_name,
                    'check_in' => $locked->check_in,
                    'check_out' => $checkOut->toDateString(),
                    'nights' => $nights,
                    'rate' => $rate,
                    'amount' => $breakdown['total'],
                    'status' => 'open',
                ]
            );

            return $folio;
        });

        return response()->json([
            'success' => true,
            'message' => 'Guest checked out — folio generated',
            'data' => [
                'reservation' => $this->present($hotelReservation->fresh()->load('room:id,number')),
                'folio' => $folio->fresh('items'),
                'nights' => $nights,
                'checkout_type' => $data['checkout_type'] ?? 'on_time',
            ],
        ]);
    }

    // ---- Helpers ------------------------------------------------------------

    private function validateReservation(Request $request, ?HotelReservation $exclude = null): array
    {
        return $request->validate([
            'room_id' => 'required|exists:hotel_rooms,id',
            'guest_id' => 'nullable|integer|exists:hotel_guests,id',
            'corporate_account_id' => 'nullable|integer|exists:hotel_corporate_accounts,id',
            'package_id' => 'nullable|integer|exists:hotel_packages,id',
            'guest_name' => 'required|string|max:150',
            'guest_phone' => 'nullable|string|max:40',
            'cnic_number' => 'nullable|string|max:40',
            'guests_count' => 'nullable|integer|min:1|max:50',
            'extra_beds' => 'nullable|integer|min:0|max:10',
            'check_in' => 'required|date',
            'check_out' => 'nullable|date|after_or_equal:check_in',
            'rate' => 'nullable|numeric|min:0',
            'advance_paid' => 'nullable|numeric|min:0',
            'status' => ['nullable', Rule::in(HotelReservation::STATUSES)],
            'booking_channel' => ['nullable', Rule::in(HotelReservation::CHANNELS)],
        ]);
    }

    /**
     * Prevent a double booking: the same room must not have an overlapping,
     * non-cancelled reservation in [check_in, check_out).
     */
    private function assertNoDoubleBooking(int $roomId, $checkIn, $checkOut, string $status, int $excludeId = 0): void
    {
        if (in_array($status, ['cancelled', 'no_show'], true)) {
            return;
        }
        $ci = \Carbon\Carbon::parse($checkIn);
        $co = $checkOut ? \Carbon\Carbon::parse($checkOut) : $ci->copy()->addDay();

        $overlap = HotelReservation::where('room_id', $roomId)
            ->where('id', '!=', $excludeId)
            ->whereNotIn('status', ['cancelled', 'no_show'])
            ->where(function ($q) use ($ci, $co) {
                $q->whereBetween('check_in', [$ci, $co])
                    ->orWhereBetween('check_out', [$ci, $co])
                    ->orWhere(function ($q2) use ($ci, $co) {
                        $q2->where('check_in', '<=', $ci)->where('check_out', '>=', $co);
                    });
            })
            ->exists();

        if ($overlap) {
            throw ValidationException::withMessages([
                'room_id' => 'This room is already booked for the selected dates (double booking prevented).',
            ]);
        }
    }

    /**
     * Recompute a room's status from its live reservations and pending
     * housekeeping, so edits/deletes/moves can never leave a room stuck in a
     * stale state. Maintenance always wins; a just-cleaned room stays cleaning
     * until the housekeeping task clears it.
     */
    private function syncRoomStatus(?HotelRoom $room): void
    {
        if (! $room) {
            return;
        }
        $current = $room->status;
        if ($current === 'maintenance') {
            return;
        }

        $now = now()->toDateString();
        $occupied = HotelReservation::where('room_id', $room->id)->where('status', 'checked_in')->exists();
        $reserved = HotelReservation::where('room_id', $room->id)
            ->where('status', 'reserved')
            ->where('check_in', '<=', $now)
            ->where(function ($q) use ($now) {
                $q->whereNull('check_out')->orWhere('check_out', '>', $now);
            })
            ->exists();
        $pendingTask = HotelHousekeepingTask::where('room_id', $room->id)->where('status', '!=', 'done')->exists();

        $next = $occupied
            ? 'occupied'
            : ($reserved
                ? 'reserved'
                : (($current === 'cleaning' || $pendingTask) ? 'cleaning' : 'available'));

        if ($next !== $current) {
            $room->update(['status' => $next]);
        }
    }

    private function currentUserId(): ?int
    {
        return request()->user()?->id;
    }

    private function present(HotelReservation $r): array
    {
        return [
            'id' => $r->id,
            'room_id' => $r->room_id,
            'room' => $r->room ? ['id' => $r->room->id, 'number' => $r->room->number, 'floor' => $r->room->floor, 'type' => $r->room->type] : null,
            'guest_id' => $r->guest_id,
            'guest' => $r->relationLoaded('guest') && $r->guest ? ['id' => $r->guest->id, 'name' => $r->guest->name, 'phone' => $r->guest->phone, 'id_number' => $r->guest->id_number] : null,
            'corporate_account_id' => $r->corporate_account_id,
            'corporate_account' => $r->corporateAccount ? ['id' => $r->corporateAccount->id, 'name' => $r->corporateAccount->name] : null,
            'booking_channel' => $r->booking_channel,
            'package_id' => $r->package_id,
            'package' => $r->package ? ['id' => $r->package->id, 'name' => $r->package->name] : null,
            'guest_name' => $r->guest_name,
            'guest_phone' => $r->guest_phone,
            'cnic_number' => $r->cnic_number,
            'id_image' => $r->id_image,
            'id_image_url' => $this->guestIdUrl($r),
            'guests_count' => $r->guests_count,
            'extra_beds' => $r->extra_beds,
            'check_in' => $r->check_in?->toDateString(),
            'check_out' => $r->check_out?->toDateString(),
            'rate' => $r->rate,
            'stay_amount' => $r->stayAmount(),
            'advance_paid' => $r->advance_paid,
            'balance_due' => $r->balance_due,
            'status' => $r->status,
            'cancelled_at' => $r->cancelled_at,
            'cancelled_by' => $r->cancelled_by,
            'cancel_reason' => $r->cancel_reason,
            'cancellation_fee' => $r->cancellation_fee,
            'folio' => $r->relationLoaded('folio') && $r->folio ? [
                'id' => $r->folio->id,
                'nights' => $r->folio->nights,
                'amount' => $r->folio->amount,
                'extras' => $r->folio->relationLoaded('items') ? $r->folio->extrasTotal() : null,
                'grand_total' => $r->folio->relationLoaded('items') ? $r->folio->grandTotal() : null,
                'status' => $r->folio->status,
            ] : null,
            'created_at' => $r->created_at,
            'updated_at' => $r->updated_at,
        ];
    }
}
