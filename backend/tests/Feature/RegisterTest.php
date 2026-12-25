<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Register;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RegisterTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@reg.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function branch(): Branch
    {
        return Branch::create(['name' => 'Main', 'code' => 'MAIN', 'is_active' => true]);
    }

    public function test_admin_can_create_register(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $r = $this->postJson('/api/v1/registers', ['name' => 'Counter 1', 'code' => 'C1', 'branch_id' => $this->branch()->id]);
        $r->assertStatus(201)->assertJsonPath('data.code', 'C1')->assertJsonPath('data.branch', 'Main');
    }

    public function test_cashier_can_list_registers(): void
    {
        $branch = $this->branch();
        Register::create(['name' => 'Counter 1', 'branch_id' => $branch->id, 'is_active' => true]);

        Sanctum::actingAs($this->user('cashier'));
        $this->getJson('/api/v1/registers')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_register_with_shifts_deactivates_not_deletes(): void
    {
        $register = Register::create(['name' => 'Counter 1', 'is_active' => true]);
        $cashier = $this->user('cashier');
        \App\Models\CashRegister::create([
            'user_id' => $cashier->id, 'register_id' => $register->id,
            'opening_balance' => 100, 'status' => 'open', 'opened_at' => now(),
        ]);

        Sanctum::actingAs($this->user('admin'));
        $this->deleteJson("/api/v1/registers/{$register->id}")
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('registers', ['id' => $register->id, 'is_active' => false]);
    }

    public function test_cashier_cannot_manage_registers(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/registers', ['name' => 'X'])->assertStatus(403);
    }
}
