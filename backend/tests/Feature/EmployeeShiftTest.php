<?php

namespace Tests\Feature;

use App\Models\EmployeeShift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class EmployeeShiftTest extends TestCase
{
    use RefreshDatabase;

    private ?User $adminUser = null;
    private ?User $staffUser = null;

    private function admin(): User
    {
        return $this->adminUser ??= User::create([
            'name' => 'Admin', 'email' => 'admin-shift@example.com', 'phone' => '+10000001201',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function staff(): User
    {
        return $this->staffUser ??= User::create([
            'name' => 'Staff One', 'email' => 'staff-shift@example.com', 'phone' => '+10000001202',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
            'employee_code' => 'EMP-001', 'designation' => 'Cashier',
        ]);
    }

    public function test_admin_can_schedule_a_shift(): void
    {
        $staff = $this->staff();
        $date = now()->addDay()->toDateString();

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/employee-shifts', [
                'user_id' => $staff->id,
                'shift_date' => $date,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'break_minutes' => 30,
                'notes' => 'Day shift',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.employee.name', 'Staff One')
            ->assertJsonPath('data.start_time', '09:00')
            ->assertJsonPath('data.end_time', '17:00');

        $this->assertDatabaseHas('employee_shifts', ['user_id' => $staff->id, 'status' => 'scheduled']);
    }

    public function test_end_must_be_after_start(): void
    {
        $staff = $this->staff();

        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/employee-shifts', [
                'user_id' => $staff->id,
                'shift_date' => now()->addDay()->toDateString(),
                'start_time' => '17:00',
                'end_time' => '09:00',
            ])
            ->assertStatus(422);
    }

    public function test_admin_can_filter_shifts_by_date_and_user(): void
    {
        $admin = $this->admin();
        $staff = $this->staff();
        $date = now()->addDay()->toDateString();

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/employee-shifts', [
            'user_id' => $staff->id, 'shift_date' => $date, 'start_time' => '09:00', 'end_time' => '17:00',
        ]);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/employee-shifts', [
            'user_id' => $staff->id, 'shift_date' => now()->addDays(2)->toDateString(), 'start_time' => '10:00', 'end_time' => '18:00',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/employee-shifts?date='.$date.'&user_id='.$staff->id)
            ->assertOk()
            ->assertJsonPath('data.meta.total', 1);
    }

    public function test_admin_can_update_shift_status(): void
    {
        $admin = $this->admin();
        $staff = $this->staff();
        $id = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/employee-shifts', [
            'user_id' => $staff->id, 'shift_date' => now()->addDay()->toDateString(), 'start_time' => '09:00', 'end_time' => '17:00',
        ])->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/employee-shifts/{$id}/status", ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');
    }

    public function test_cashier_cannot_schedule_a_shift(): void
    {
        $this->actingAs($this->staff(), 'sanctum')
            ->postJson('/api/v1/employee-shifts', [
                'user_id' => $this->staff()->id,
                'shift_date' => now()->addDay()->toDateString(),
                'start_time' => '09:00',
                'end_time' => '17:00',
            ])
            ->assertStatus(403);
    }

    public function test_admin_can_delete_a_shift(): void
    {
        $admin = $this->admin();
        $staff = $this->staff();
        $id = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/employee-shifts', [
            'user_id' => $staff->id, 'shift_date' => now()->addDay()->toDateString(), 'start_time' => '09:00', 'end_time' => '17:00',
        ])->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/employee-shifts/{$id}")
            ->assertOk();

        $this->assertDatabaseMissing('employee_shifts', ['id' => $id]);
    }

    public function test_unauthenticated_is_rejected(): void
    {
        $this->getJson('/api/v1/employee-shifts')->assertStatus(401);
    }
}
