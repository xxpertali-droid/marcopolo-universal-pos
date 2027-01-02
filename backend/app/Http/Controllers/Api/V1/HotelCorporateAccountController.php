<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\HotelCorporateAccount;
use App\Models\HotelReservation;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Hotel corporate accounts — companies that pay for their guests' stays on
 * account. A reservation linked via `corporate_account_id` becomes a corporate
 * receivable; the statement aggregates those reservations' folios into a
 * billed / advance / outstanding summary bounded by the account's credit limit.
 */
class HotelCorporateAccountController extends Controller
{
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $paginator = HotelCorporateAccount::query()
            ->withCount('reservations')
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = $request->input('search');
                $q->where(fn ($q) => $q->where('name', 'like', "%{$s}%")
                    ->orWhere('contact_person', 'like', "%{$s}%")
                    ->orWhere('phone', 'like', "%{$s}%"));
            })
            ->when($request->filled('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->latest()
            ->paginate($per)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Corporate accounts retrieved',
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

    public function store(Request $request)
    {
        $data = $this->validateAccount($request);

        $account = HotelCorporateAccount::create(array_merge($data, [
            'credit_limit' => $data['credit_limit'] ?? 0,
            'discount_pct' => $data['discount_pct'] ?? 0,
            'payment_terms_days' => $data['payment_terms_days'] ?? 0,
            'is_active' => $data['is_active'] ?? true,
            'created_by' => $request->user()->id,
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Corporate account created',
            'data' => $this->present($account->loadCount('reservations')),
        ], 201);
    }

    public function show(HotelCorporateAccount $hotelCorporateAccount)
    {
        $account = $hotelCorporateAccount->loadCount('reservations');

        return response()->json([
            'success' => true,
            'message' => 'Corporate account retrieved',
            'data' => $this->present($account),
        ]);
    }

    public function update(Request $request, HotelCorporateAccount $hotelCorporateAccount)
    {
        $data = $this->validateAccount($request, $hotelCorporateAccount);

        $hotelCorporateAccount->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Corporate account updated',
            'data' => $this->present($hotelCorporateAccount->fresh()->loadCount('reservations')),
        ]);
    }

    public function destroy(HotelCorporateAccount $hotelCorporateAccount)
    {
        // Refuse to delete an account that still bills reservations — re-point or
        // delete the reservations first. This never silently orphans a receivable.
        if ($hotelCorporateAccount->reservations()->exists()) {
            throw ValidationException::withMessages([
                'account' => 'This account still has reservations billed to it; reassign or remove them first.',
            ]);
        }

        $hotelCorporateAccount->delete();

        return response()->json([
            'success' => true,
            'message' => 'Corporate account deleted',
        ]);
    }

    /**
     * The account's corporate billing statement: every reservation billed to it,
     * plus the aggregate billed / advance / outstanding and credit headroom.
     */
    public function statements(HotelCorporateAccount $hotelCorporateAccount)
    {
        $reservations = $hotelCorporateAccount->reservations()
            ->with('room:id,number,type', 'folio.items')
            ->latest()
            ->limit(500)
            ->get();

        $billedStatuses = ['reserved', 'checked_in', 'checked_out'];

        $rows = $reservations->map(function (HotelReservation $r) {
            $folio = $r->relationLoaded('folio') ? $r->folio : null;
            $grandTotal = $folio ? $folio->grandTotal() : $r->stayAmount();
            $advance = (float) $r->advance_paid;
            $paid = $folio && $folio->status === 'paid';
            $outstanding = $paid ? 0 : round(max(0, $grandTotal - $advance), 2);

            return [
                'id' => $r->id,
                'guest_name' => $r->guest_name,
                'room' => $r->room ? ['id' => $r->room->id, 'number' => $r->room->number, 'type' => $r->room->type] : null,
                'check_in' => $r->check_in?->toDateString(),
                'check_out' => $r->check_out?->toDateString(),
                'status' => $r->status,
                'grand_total' => $grandTotal,
                'advance_paid' => $advance,
                'balance_due' => round(max(0, $grandTotal - $advance), 2),
                'outstanding' => $outstanding,
                'folio_status' => $folio?->status,
            ];
        });

        $billed = $rows->whereIn('status', $billedStatuses);

        $summary = [
            'reservation_count' => $billed->count(),
            'total_billed' => round($billed->sum('grand_total'), 2),
            'total_advance' => round($billed->sum('advance_paid'), 2),
            'total_outstanding' => round($billed->sum('outstanding'), 2),
            'credit_limit' => (float) $hotelCorporateAccount->credit_limit,
            'credit_used' => round($billed->sum('outstanding'), 2),
            'credit_remaining' => round(max(0, (float) $hotelCorporateAccount->credit_limit - $billed->sum('outstanding')), 2),
        ];

        return response()->json([
            'success' => true,
            'message' => 'Corporate account statement',
            'data' => [
                'account' => $this->present($hotelCorporateAccount->loadCount('reservations')),
                'summary' => $summary,
                'reservations' => $rows->values(),
            ],
        ]);
    }

    // ---- Helpers ------------------------------------------------------------

    private function validateAccount(Request $request, ?HotelCorporateAccount $exclude = null): array
    {
        return $request->validate([
            'name' => 'required|string|max:200',
            'contact_person' => 'nullable|string|max:150',
            'phone' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:150',
            'address' => 'nullable|string|max:500',
            'credit_limit' => 'nullable|numeric|min:0',
            'discount_pct' => 'nullable|numeric|min:0|max:100',
            'payment_terms_days' => 'nullable|integer|min:0|max:3650',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:2000',
        ]);
    }

    private function present(HotelCorporateAccount $a): array
    {
        return [
            'id' => $a->id,
            'name' => $a->name,
            'contact_person' => $a->contact_person,
            'phone' => $a->phone,
            'email' => $a->email,
            'address' => $a->address,
            'credit_limit' => $a->credit_limit,
            'discount_pct' => $a->discount_pct,
            'payment_terms_days' => $a->payment_terms_days,
            'is_active' => $a->is_active,
            'notes' => $a->notes,
            'reservations_count' => $a->reservations_count ?? null,
            'created_by' => $a->created_by,
            'created_at' => $a->created_at,
            'updated_at' => $a->updated_at,
        ];
    }
}
