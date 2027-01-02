<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Models\EmployeeShift;
use App\Models\Register;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class EmployeeShiftController extends Controller
{
    use HandlesBulkActions;

    /**
     * Bulk shift actions (admin). Shifts have no business_type column — scope
     * through the owning employee instead.
     * Supported: delete, status (scheduled/completed/cancelled), edit (notes).
     */
    public function bulk(Request $request)
    {
        $query = EmployeeShift::query()
            ->whereHas('employee', fn ($q) => $q->where(Setting::activeBusinessScope()));

        return $this->bulkAction($request, $query, [
            'delete' => fn (Collection $rows) => $this->bulkDelete($rows),
            'status' => fn (Collection $rows) => $this->bulkEditAction($request, $rows, [
                'status' => ['type' => 'string'],
            ]),
            'edit' => fn (Collection $rows) => $this->bulkEditAction($request, $rows, [
                'notes' => ['type' => 'string'],
                'break_minutes' => ['type' => 'number'],
            ]),
        ], 'shifts', null);
    }
    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $query = EmployeeShift::with(['employee:id,name,employee_code,designation', 'register:id,name'])
            ->whereHas('employee', \App\Models\Setting::activeBusinessScope())
            ->latest('shift_date');

        if ($request->has('user_id')) {
            $query->where('user_id', $request->input('user_id'));
        }
        if ($request->has('date')) {
            $query->where('shift_date', $request->input('date'));
        }
        if ($request->has('status')) {
            $query->where('status', $request->input('status'));
        }

        $paginator = $query->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Shifts retrieved successfully',
            'data' => [
                'items' => collect($paginator->items())->map(fn ($s) => $this->present($s)),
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
        $data = $request->validate($this->rules());

        $shift = EmployeeShift::create([
            'user_id' => $data['user_id'],
            'shift_date' => $data['shift_date'],
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'break_minutes' => $data['break_minutes'] ?? 0,
            'register_id' => $data['register_id'] ?? null,
            'notes' => $data['notes'] ?? null,
            'status' => $data['status'] ?? 'scheduled',
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Shift scheduled successfully',
            'data' => $this->present($shift->load('employee:id,name,employee_code,designation', 'register:id,name')),
        ], 201);
    }

    public function update(Request $request, EmployeeShift $employeeShift)
    {
        $data = $request->validate($this->rules());

        $employeeShift->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Shift updated successfully',
            'data' => $this->present($employeeShift->fresh()->load('employee:id,name,employee_code,designation', 'register:id,name')),
        ]);
    }

    /**
     * Change a shift's status (scheduled → completed / cancelled). Used by the
     * roster to close out a day's shift.
     */
    public function status(Request $request, EmployeeShift $employeeShift)
    {
        $data = $request->validate([
            'status' => 'required|in:'.implode(',', EmployeeShift::STATUSES),
        ]);

        $employeeShift->update(['status' => $data['status']]);

        return response()->json([
            'success' => true,
            'message' => 'Shift status updated',
            'data' => $this->present($employeeShift->fresh()->load('employee:id,name,employee_code,designation', 'register:id,name')),
        ]);
    }

    public function destroy(EmployeeShift $employeeShift)
    {
        $employeeShift->delete();

        return response()->json([
            'success' => true,
            'message' => 'Shift deleted successfully',
        ]);
    }

    private function rules(): array
    {
        return [
            'user_id' => 'required|exists:users,id',
            'shift_date' => 'required|date',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i|after:start_time',
            'break_minutes' => 'nullable|integer|min:0|max:600',
            'register_id' => 'nullable|exists:registers,id',
            'notes' => 'nullable|string|max:500',
            'status' => 'nullable|in:'.implode(',', EmployeeShift::STATUSES),
        ];
    }

    private function present(EmployeeShift $s): array
    {
        return [
            'id' => $s->id,
            'user_id' => $s->user_id,
            'employee' => $s->employee ? [
                'id' => $s->employee->id,
                'name' => $s->employee->name,
                'employee_code' => $s->employee->employee_code,
                'designation' => $s->employee->designation,
            ] : null,
            'shift_date' => $s->shift_date?->toDateString(),
            'start_time' => $s->start_time?->format('H:i'),
            'end_time' => $s->end_time?->format('H:i'),
            'break_minutes' => $s->break_minutes,
            'register_id' => $s->register_id,
            'register' => $s->register ? ['id' => $s->register->id, 'name' => $s->register->name] : null,
            'notes' => $s->notes,
            'status' => $s->status,
            'created_at' => $s->created_at,
            'updated_at' => $s->updated_at,
        ];
    }
}
