<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\HotelHousekeepingTask;
use App\Models\HotelRoom;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class HotelHousekeepingController extends Controller
{
    public function index(Request $request)
    {
        $query = HotelHousekeepingTask::with('room:id,number,floor', 'assignee:id,name')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->input('status')))
            ->when($request->filled('room_id'), fn ($q) => $q->where('room_id', $request->input('room_id')))
            ->latest();

        return response()->json([
            'success' => true,
            'message' => 'Housekeeping tasks retrieved',
            'data' => $query->limit(300)->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'room_id' => 'required|exists:hotel_rooms,id',
            'task_type' => 'nullable|string|max:40',
            'assigned_to' => 'nullable|exists:users,id',
            'priority' => ['nullable', Rule::in(['low', 'normal', 'high'])],
            'notes' => 'nullable|string|max:1000',
        ]);

        $task = HotelHousekeepingTask::create(array_merge($data, [
            'task_type' => $data['task_type'] ?? 'cleaning',
            'priority' => $data['priority'] ?? 'normal',
            'status' => 'pending',
            'created_by' => $request->user()->id,
        ]));

        // A pending cleaning task puts the room into cleaning (unless it is
        // occupied by a guest — never yank a checked-in room — or under
        // maintenance — never override an out-of-order room).
        $room = HotelRoom::findOrFail($data['room_id']);
        if ($task->task_type === 'cleaning' && ! in_array($room->status, ['occupied', 'maintenance'], true)) {
            $room->update(['status' => 'cleaning']);
        }

        return response()->json([
            'success' => true,
            'message' => 'Housekeeping task created',
            'data' => $task->fresh('room:id,number', 'assignee:id,name'),
        ], 201);
    }

    public function status(Request $request, HotelHousekeepingTask $task)
    {
        $data = $request->validate(['status' => ['required', Rule::in(HotelHousekeepingTask::STATUSES)]]);

        $task->update([
            'status' => $data['status'],
            'completed_at' => $data['status'] === 'done' ? now() : null,
        ]);

        // Completing a cleaning task frees the room (if it is still cleaning).
        if ($data['status'] === 'done' && $task->task_type === 'cleaning') {
            $room = $task->room;
            if ($room && $room->status === 'cleaning') {
                $room->update(['status' => 'available']);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Housekeeping status updated',
            'data' => $task->fresh('room:id,number', 'assignee:id,name'),
        ]);
    }

    public function destroy(HotelHousekeepingTask $task)
    {
        $task->delete();

        return response()->json([
            'success' => true,
            'message' => 'Housekeeping task deleted',
        ]);
    }
}
