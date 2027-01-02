<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\HotelMaintenanceRequest;
use App\Models\HotelRoom;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Hotel maintenance requests — report a room fault, assign it, track it to
 * resolution. A request keeps a room out of order; resolving frees it.
 */
class HotelMaintenanceController extends Controller
{
    public function index(Request $request)
    {
        $query = HotelMaintenanceRequest::with('room:id,number,floor,type', 'reporter:id,name', 'assignee:id,name')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('room_id'), fn ($q) => $q->where('room_id', $request->input('room_id')))
            ->when($request->filled('priority'), fn ($q) => $q->where('priority', $request->input('priority')))
            ->latest();

        return response()->json([
            'success' => true,
            'message' => 'Maintenance requests retrieved',
            'data' => $query->limit(300)->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'room_id' => 'required|exists:hotel_rooms,id',
            'title' => 'required|string|max:200',
            'category' => ['nullable', Rule::in(HotelMaintenanceRequest::CATEGORIES)],
            'priority' => ['nullable', Rule::in(['low', 'normal', 'high', 'critical'])],
            'assigned_to' => 'nullable|exists:users,id',
            'notes' => 'nullable|string|max:2000',
        ]);

        $requestObj = HotelMaintenanceRequest::create(array_merge($data, [
            'category' => $data['category'] ?? 'general',
            'priority' => $data['priority'] ?? 'normal',
            'status' => 'open',
            'reported_by' => $request->user()->id,
        ]));

        // An open request puts the room out of order — unless a guest is
        // checked in (never yank an occupied room) or it is already maintenance.
        $room = HotelRoom::findOrFail($data['room_id']);
        if (! in_array($room->status, ['occupied', 'maintenance'], true)) {
            $room->update(['status' => 'maintenance']);
        }

        return response()->json([
            'success' => true,
            'message' => 'Maintenance request created',
            'data' => $requestObj->fresh('room:id,number,type', 'reporter:id,name', 'assignee:id,name'),
        ], 201);
    }

    public function status(Request $request, HotelMaintenanceRequest $hotelMaintenanceRequest)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(HotelMaintenanceRequest::STATUSES)],
            'assigned_to' => 'nullable|exists:users,id',
        ]);

        $hotelMaintenanceRequest->update([
            'status' => $data['status'],
            'resolved_at' => $data['status'] === 'resolved' ? now() : null,
            'assigned_to' => $data['assigned_to'] ?? $hotelMaintenanceRequest->assigned_to,
        ]);

        // Resolving the last open request on the room frees it back to available
        // (only if no other request is still open and the room is not occupied).
        if ($data['status'] === 'resolved') {
            $this->syncRoom($hotelMaintenanceRequest->room_id);
        }

        return response()->json([
            'success' => true,
            'message' => 'Maintenance status updated',
            'data' => $hotelMaintenanceRequest->fresh('room:id,number,type', 'reporter:id,name', 'assignee:id,name'),
        ]);
    }

    public function update(Request $request, HotelMaintenanceRequest $hotelMaintenanceRequest)
    {
        $data = $request->validate([
            'title' => 'sometimes|string|max:200',
            'category' => ['sometimes', Rule::in(HotelMaintenanceRequest::CATEGORIES)],
            'priority' => ['sometimes', Rule::in(['low', 'normal', 'high', 'critical'])],
            'assigned_to' => 'nullable|exists:users,id',
            'notes' => 'nullable|string|max:2000',
        ]);

        $hotelMaintenanceRequest->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Maintenance request updated',
            'data' => $hotelMaintenanceRequest->fresh('room:id,number,type', 'reporter:id,name', 'assignee:id,name'),
        ]);
    }

    public function destroy(HotelMaintenanceRequest $hotelMaintenanceRequest)
    {
        $roomId = $hotelMaintenanceRequest->room_id;
        $hotelMaintenanceRequest->delete();
        $this->syncRoom($roomId);

        return response()->json([
            'success' => true,
            'message' => 'Maintenance request deleted',
        ]);
    }

    /**
     * Recompute a room's status after a request is resolved/removed: if no other
     * open maintenance request remains and the room is not occupied, free it.
     */
    private function syncRoom(int $roomId): void
    {
        $room = HotelRoom::find($roomId);
        if (! $room) {
            return;
        }
        if ($room->status === 'occupied') {
            return;
        }

        $stillOpen = HotelMaintenanceRequest::where('room_id', $roomId)->where('status', '!=', 'resolved')->exists();
        if (! $stillOpen && $room->status === 'maintenance') {
            $room->update(['status' => 'available']);
        }
    }
}
