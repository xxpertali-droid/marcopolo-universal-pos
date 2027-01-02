<?php

namespace Tests\Feature;

use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentMethodTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@pm.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    public function test_admin_can_create_method(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $r = $this->postJson('/api/v1/payment-methods', ['name' => 'Cheque', 'code' => 'cheque', 'is_cash' => false]);
        $r->assertStatus(201)->assertJsonPath('data.code', 'cheque');
    }

    public function test_duplicate_code_rejected(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->postJson('/api/v1/payment-methods', ['name' => 'Cash', 'code' => 'cash'])->assertStatus(201);
        $this->postJson('/api/v1/payment-methods', ['name' => 'Cash 2', 'code' => 'cash'])->assertStatus(422);
    }

    public function test_cashier_sees_only_active_methods(): void
    {
        PaymentMethod::create(['name' => 'Cash', 'code' => 'cash', 'is_cash' => true]);
        PaymentMethod::create(['name' => 'Card', 'code' => 'card', 'is_cash' => false]);
        PaymentMethod::create(['name' => 'Retired', 'code' => 'retired', 'is_cash' => false, 'is_active' => false]);

        Sanctum::actingAs($this->user('cashier'));
        $this->getJson('/api/v1/payment-methods')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonMissing(['code' => 'retired']);
    }

    public function test_used_method_deactivates_instead_of_deleting(): void
    {
        $method = PaymentMethod::create(['name' => 'Cash', 'code' => 'cash', 'is_cash' => true]);
        $order = \App\Models\PosOrder::create([
            'order_number' => 'POS-TEST', 'user_id' => $this->user('cashier')->id,
            'subtotal' => 10, 'total' => 10, 'payment_method' => 'cash', 'status' => 'paid',
        ]);
        \App\Models\Payment::create([
            'pos_order_id' => $order->id, 'payment_method_id' => $method->id,
            'amount' => 10, 'change_amount' => 0, 'status' => 'paid',
        ]);

        Sanctum::actingAs($this->user('admin'));
        $this->deleteJson("/api/v1/payment-methods/{$method->id}")
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('payment_methods', ['id' => $method->id, 'is_active' => false]);
    }

    public function test_cashier_cannot_mutate_methods(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/payment-methods', ['name' => 'X', 'code' => 'x'])->assertStatus(403);
    }

    public function test_unauthenticated_forbidden(): void
    {
        $this->getJson('/api/v1/payment-methods')->assertStatus(401);
    }
}
