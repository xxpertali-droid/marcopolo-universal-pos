<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\PosOrder;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class EmployeeController extends Controller
{
    use GuardsBusinessType;

    /**
     * Staff roster with employee fields + today's attendance (admin).
     */
    public function index(Request $request)
    {
        $staff = User::whereIn('role', ['admin', 'cashier'])
            ->where(\App\Models\Setting::activeBusinessScope())
            ->withCount(['posOrders as sales_count' => fn ($q) => $q->where('status', 'paid')])
            ->with(['branch:id,name'])
            ->orderBy('name')
            ->get()
            ->map(fn (User $u) => $this->present($u));

        return response()->json([
            'success' => true,
            'message' => 'Employees retrieved',
            'data' => $staff,
        ]);
    }

    /**
     * Update employee profile fields (admin). Auth fields are not touched here.
     */
    public function update(Request $request, User $user)
    {
        $this->assertInActiveBusiness($user);

        $data = $request->validate([
            'employee_code' => 'nullable|string|max:50|unique:users,employee_code,'.$user->id,
            'designation' => 'nullable|string|max:120',
            'hire_date' => 'nullable|date',
            'base_salary' => 'nullable|numeric|min:0',
            'commission_rate' => 'nullable|numeric|min:0|max:100',
        ]);

        $user->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Employee updated',
            'data' => $this->present($user->fresh('branch:id,name')),
        ]);
    }

    /**
     * Staff check-in for today (self-service, cashier + admin).
     */
    public function checkIn(Request $request)
    {
        $today = now()->toDateString();
        $record = AttendanceRecord::firstOrCreate(
            ['user_id' => $request->user()->id, 'date' => $today],
            ['check_in' => now(), 'status' => AttendanceRecord::STATUS_PRESENT]
        );

        if ($record->check_out) {
            return response()->json([
                'success' => false,
                'message' => 'You have already checked out for today.',
            ], 422);
        }

        if (! $record->check_in) {
            $record->update(['check_in' => now()]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Checked in',
            'data' => $record->fresh(),
        ], 201);
    }

    /**
     * Staff check-out for today (self-service).
     */
    public function checkOut(Request $request)
    {
        $record = AttendanceRecord::where('user_id', $request->user()->id)
            ->where('date', now()->toDateString())
            ->first();

        if (! $record || ! $record->check_in) {
            return response()->json([
                'success' => false,
                'message' => 'You have not checked in today.',
            ], 422);
        }

        if ($record->check_out) {
            return response()->json([
                'success' => false,
                'message' => 'You have already checked out for today.',
            ], 422);
        }

        $record->update(['check_out' => now()]);

        return response()->json([
            'success' => true,
            'message' => 'Checked out',
            'data' => $record->fresh(),
        ]);
    }

    /**
     * Attendance log (admin): filterable by date range and staff member.
     */
    public function attendanceIndex(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 15), 1), 100);

        $paginator = AttendanceRecord::with('user:id,name,designation')
            ->whereHas('user', \App\Models\Setting::activeBusinessScope())
            ->when($request->filled('from'), fn ($q) => $q->whereDate('date', '>=', $request->string('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('date', '<=', $request->string('to')))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->latest('date')
            ->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Attendance retrieved',
            'data' => [
                'items' => collect($paginator->items())->map(fn (AttendanceRecord $r) => $this->presentAttendance($r)),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    /**
     * Sales commission per employee over a period: paid sales × commission rate.
     */
    public function commission(Request $request)
    {
        $from = $request->filled('from') ? Carbon::parse($request->string('from'))->startOfDay() : Carbon::today()->startOfMonth();
        $to = $request->filled('to') ? Carbon::parse($request->string('to'))->endOfDay() : Carbon::today()->endOfDay();

        $users = User::whereIn('role', ['admin', 'cashier'])
            ->where(\App\Models\Setting::activeBusinessScope())
            ->where('commission_rate', '>', 0)
            ->orderBy('name')
            ->get();
        $userIds = $users->pluck('id');

        // Aggregate paid sales per cashier directly (reliable across engines).
        $totals = PosOrder::where('status', 'paid')
            ->whereBetween('created_at', [$from, $to])
            ->whereIn('user_id', $userIds)
            ->selectRaw('user_id, COUNT(*) as sales_count, COALESCE(SUM(total), 0) as sales_total')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $rows = $users->map(function (User $u) use ($totals) {
            $t = $totals->get($u->id);
            $salesTotal = (float) ($t->sales_total ?? 0);

            return [
                'id' => $u->id,
                'name' => $u->name,
                'designation' => $u->designation,
                'commission_rate' => number_format((float) $u->commission_rate, 2, '.', ''),
                'sales_count' => (int) ($t->sales_count ?? 0),
                'sales_total' => number_format(round($salesTotal, 2), 2, '.', ''),
                'commission' => number_format(round($salesTotal * ((float) $u->commission_rate / 100), 2), 2, '.', ''),
            ];
        });

        $totalCommission = round($rows->sum('commission'), 2);

        return response()->json([
            'success' => true,
            'message' => 'Commission report retrieved',
            'data' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'total_commission' => number_format($totalCommission, 2, '.', ''),
                'items' => $rows,
            ],
        ]);
    }

    private function present(User $u): array
    {
        $today = AttendanceRecord::where('user_id', $u->id)->where('date', now()->toDateString())->first();

        return [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'role' => $u->role,
            'employee_code' => $u->employee_code,
            'designation' => $u->designation,
            'hire_date' => $u->hire_date,
            'base_salary' => $u->base_salary,
            'commission_rate' => $u->commission_rate,
            'branch_id' => $u->branch_id,
            'branch' => $u->relationLoaded('branch') ? $u->branch?->name : null,
            'sales_count' => $u->sales_count ?? $u->posOrders()->where('status', 'paid')->count(),
            'attendance_today' => $today ? $this->presentAttendance($today) : null,
        ];
    }

    private function presentAttendance(AttendanceRecord $r): array
    {
        return [
            'id' => $r->id,
            'user_id' => $r->user_id,
            'employee' => $r->relationLoaded('user') ? $r->user?->name : null,
            'date' => $r->date,
            'check_in' => $r->check_in,
            'check_out' => $r->check_out,
            'hours_worked' => $r->hoursWorked(),
            'status' => $r->status,
            'notes' => $r->notes,
        ];
    }
}
