<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\HotelPackage;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Hotel packages — pre-defined stay bundles (room + meals + amenities) sold at
 * a package price. A reservation linked via `package_id` is priced from the
 * package; the package CRUD lives here, admin-only, gated by `module:rooms`.
 */
class HotelPackageController extends Controller
{
    public function index(Request $request)
    {
        $query = HotelPackage::query()
            ->withCount('reservations')
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = $request->input('search');
                $q->where(fn ($q) => $q->where('name', 'like', "%{$s}%")->orWhere('includes', 'like', "%{$s}%"));
            })
            ->when($request->filled('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->when($request->boolean('active_only'), fn ($q) => $q->where('is_active', true))
            ->latest();

        $items = $request->boolean('all')
            ? $query->get()
            : $query->limit(300)->get();

        return response()->json([
            'success' => true,
            'message' => 'Hotel packages retrieved',
            'data' => ['items' => $items->map(fn ($p) => $this->present($p))],
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validatePackage($request);

        $package = HotelPackage::create(array_merge($data, [
            'is_active' => $data['is_active'] ?? true,
            'created_by' => $request->user()->id,
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Hotel package created',
            'data' => $this->present($package->loadCount('reservations')),
        ], 201);
    }

    public function show(HotelPackage $hotelPackage)
    {
        return response()->json([
            'success' => true,
            'message' => 'Hotel package retrieved',
            'data' => $this->present($hotelPackage->loadCount('reservations')),
        ]);
    }

    public function update(Request $request, HotelPackage $hotelPackage)
    {
        $data = $this->validatePackage($request, $hotelPackage);

        $hotelPackage->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Hotel package updated',
            'data' => $this->present($hotelPackage->fresh()->loadCount('reservations')),
        ]);
    }

    public function destroy(HotelPackage $hotelPackage)
    {
        // Refuse to delete a package still attached to a reservation — re-point or
        // remove the reservations first (never silently reprice a booked stay).
        if ($hotelPackage->reservations()->exists()) {
            throw ValidationException::withMessages([
                'package' => 'This package is still used by a reservation; reassign or remove it first.',
            ]);
        }

        $hotelPackage->delete();

        return response()->json([
            'success' => true,
            'message' => 'Hotel package deleted',
        ]);
    }

    // ---- Helpers ------------------------------------------------------------

    private function validatePackage(Request $request, ?HotelPackage $exclude = null): array
    {
        return $request->validate([
            'name' => 'required|string|max:150',
            'description' => 'nullable|string|max:1000',
            'includes' => 'nullable|string|max:500',
            'room_type' => 'nullable|string|max:100',
            'rate_type' => ['required', Rule::in(HotelPackage::RATE_TYPES)],
            'price' => 'required|numeric|min:0',
            'valid_from' => 'nullable|date',
            'valid_to' => 'nullable|date|after_or_equal:valid_from',
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:1000',
        ]);
    }

    private function present(HotelPackage $p): array
    {
        return [
            'id' => $p->id,
            'name' => $p->name,
            'description' => $p->description,
            'includes' => $p->includes,
            'room_type' => $p->room_type,
            'rate_type' => $p->rate_type,
            'price' => $p->price,
            'valid_from' => $p->valid_from?->toDateString(),
            'valid_to' => $p->valid_to?->toDateString(),
            'is_active' => $p->is_active,
            'notes' => $p->notes,
            'reservations_count' => $p->reservations_count ?? null,
            'created_by' => $p->created_by,
            'created_at' => $p->created_at,
            'updated_at' => $p->updated_at,
        ];
    }
}
