<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\HotelRoom;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class HotelRoomController extends Controller
{
    use HandlesBulkActions;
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

    /**
     * Bulk room actions (admin, module-gated). Rooms are platform-level rows.
     * Supported: delete, activate, deactivate, edit (status / is_active).
     */
    public function bulk(Request $request)
    {
        return $this->bulkAction($request, HotelRoom::query(), [
            'delete' => fn (Collection $rows) => $this->bulkDelete($rows),
            'activate' => fn (Collection $rows) => $this->bulkSetActive($rows, true),
            'deactivate' => fn (Collection $rows) => $this->bulkSetActive($rows, false),
            'edit' => fn (Collection $rows) => $this->bulkEditAction($request, $rows, [
                'status' => ['type' => 'string'],
                'is_active' => ['type' => 'bool'],
            ]),
        ], 'rooms', null);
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
