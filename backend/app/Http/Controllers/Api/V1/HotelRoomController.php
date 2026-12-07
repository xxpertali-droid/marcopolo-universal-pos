<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\HotelRoom;
use Illuminate\Http\Request;

class HotelRoomController extends Controller
{
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $query = HotelRoom::query();
        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        $paginator = $query->latest()->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Rooms retrieved successfully',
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

    public function show(HotelRoom $hotelRoom)
    {
        return response()->json([
            'success' => true,
            'message' => 'Room retrieved successfully',
            'data' => $this->present($hotelRoom),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'number' => 'required|string|max:50|unique:hotel_rooms,number',
            'floor' => 'nullable|string|max:50',
            'type' => 'required|string|max:100',
            'rate_per_night' => 'required|numeric|min:0',
            'status' => 'nullable|in:available,occupied,cleaning,maintenance',
            'is_active' => 'nullable|boolean',
        ]);

        $room = HotelRoom::create($data);

        return response()->json([
            'success' => true,
            'message' => 'Room created successfully',
            'data' => $this->present($room),
        ], 201);
    }

    public function update(Request $request, HotelRoom $hotelRoom)
    {
        $data = $request->validate([
            'number' => 'required|string|max:50|unique:hotel_rooms,number,'.$hotelRoom->id,
            'floor' => 'nullable|string|max:50',
            'type' => 'required|string|max:100',
            'rate_per_night' => 'required|numeric|min:0',
            'status' => 'nullable|in:available,occupied,cleaning,maintenance',
            'is_active' => 'nullable|boolean',
        ]);

        $hotelRoom->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Room updated successfully',
            'data' => $this->present($hotelRoom->fresh()),
        ]);
    }

    public function destroy(HotelRoom $hotelRoom)
    {
        $hotelRoom->delete();

        return response()->json([
            'success' => true,
            'message' => 'Room deleted successfully',
        ]);
    }

    private function present(HotelRoom $r): array
    {
        return [
            'id' => $r->id,
            'number' => $r->number,
            'floor' => $r->floor,
            'type' => $r->type,
            'rate_per_night' => $r->rate_per_night,
            'status' => $r->status,
            'is_active' => (bool) $r->is_active,
            'created_at' => $r->created_at,
            'updated_at' => $r->updated_at,
        ];
    }
}
