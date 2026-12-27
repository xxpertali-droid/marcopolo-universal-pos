<?php

namespace Tests\Feature;

use App\Models\Deal;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\PaymentMethod;
use App\Models\PosOrder;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * M5: Cross-business isolation on the Deal, ModifierGroup and Payment paths.
 *
 * An authenticated admin scoped to one business type must never read, update or
 * delete a Deal / ModifierGroup that belongs to another business type (IDOR via
 * route-model binding), and must never record or read payments against an order
 * that belongs to another business. Same-business operations keep working.
 */
class CrossBusinessDealModifierPaymentIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'restaurant';
    private const B = 'grocery';

    private function setBusiness(string $type): void
    {
        Setting::set('business_type', $type);
    }

    private function user(string $role = 'admin', string $email = 'dm@test.local'): User
    {
        return User::create([
            'name' => ucfirst($role).' User',
            'email' => $email,
            'phone' => '+1'.substr(md5($email), 0, 9),
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function deal(string $type, string $name = null): Deal
    {
        return Deal::create([
            'name' => $name ?? 'Deal-'.$type.'-'.substr(md5(uniqid('', true)), 0, 12),
            'price' => 100,
            'business_type' => $type,
            'is_active' => true,
        ]);
    }

    private function group(string $type, string $name = null): ModifierGroup
    {
        return ModifierGroup::create([
            'name' => $name ?? 'Group-'.$type.'-'.substr(md5(uniqid('', true)), 0, 12),
            'business_type' => $type,
            'is_required' => true,
            'is_active' => true,
        ]);
    }

    private function orderFor(string $type, User $cashier): PosOrder
    {
        return PosOrder::create([
            'order_number' => 'ORD-'.substr(md5(uniqid('', true)), 0, 12),
            'user_id' => $cashier->id,
            'branch_id' => $cashier->branch_id,
            'business_type' => $type,
            'subtotal' => 100, 'tax' => 0, 'discount_amount' => 0,
            'total' => 100, 'paid_amount' => 100, 'credit_amount' => 0,
            'payment_method' => 'cash', 'status' => 'paid',
        ]);
    }

    // ---- Deals: admin of A cannot read/update/delete B's deal ----

    public function test_business_a_cannot_show_business_b_deal(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'd1@test.local');
        $foreign = $this->deal(self::B);
        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/deals/{$foreign->id}")->assertStatus(403);
    }

    public function test_business_a_can_show_own_deal(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'd2@test.local');
        $mine = $this->deal(self::A);
        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/deals/{$mine->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $mine->id);
    }

    public function test_business_a_cannot_update_business_b_deal(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'd3@test.local');
        $foreign = $this->deal(self::B);
        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/deals/{$foreign->id}", ['name' => 'Hacked', 'price' => 1])
            ->assertStatus(403);
        $this->assertStringStartsWith('Deal-grocery-', $foreign->fresh()->name);
    }

    public function test_business_a_can_update_own_deal(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'd4@test.local');
        $mine = $this->deal(self::A);
        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/deals/{$mine->id}", ['name' => 'Updated Combo', 'price' => 150])
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Updated Combo');
    }

    public function test_business_a_cannot_delete_business_b_deal(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'd5@test.local');
        $foreign = $this->deal(self::B);
        Sanctum::actingAs($admin);

        $this->deleteJson("/api/v1/deals/{$foreign->id}")->assertStatus(403);
        $this->assertDatabaseHas('deals', ['id' => $foreign->id]);
    }

    public function test_business_a_can_delete_own_deal(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'd6@test.local');
        $mine = $this->deal(self::A);
        Sanctum::actingAs($admin);

        $this->deleteJson("/api/v1/deals/{$mine->id}")
            ->assertStatus(200);
        $this->assertDatabaseMissing('deals', ['id' => $mine->id]);
    }

    // ---- Modifier groups: admin of A cannot update/delete B's group ----

    public function test_business_a_cannot_update_business_b_modifier_group(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'm1@test.local');
        $foreign = $this->group(self::B);
        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/modifiers/groups/{$foreign->id}", ['name' => 'Hacked'])
            ->assertStatus(403);
        $this->assertStringStartsWith('Group-grocery-', $foreign->fresh()->name);
    }

    public function test_business_a_can_update_own_modifier_group(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'm2@test.local');
        $mine = $this->group(self::A);
        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/modifiers/groups/{$mine->id}", ['name' => 'Updated Group'])
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Updated Group');
    }

    public function test_business_a_cannot_delete_business_b_modifier_group(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'm3@test.local');
        $foreign = $this->group(self::B);
        Sanctum::actingAs($admin);

        $this->deleteJson("/api/v1/modifiers/groups/{$foreign->id}")->assertStatus(403);
        $this->assertDatabaseHas('modifier_groups', ['id' => $foreign->id]);
    }

    public function test_business_a_can_delete_own_modifier_group(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'm4@test.local');
        $mine = $this->group(self::A);
        Sanctum::actingAs($admin);

        $this->deleteJson("/api/v1/modifiers/groups/{$mine->id}")
            ->assertStatus(200);
        $this->assertDatabaseMissing('modifier_groups', ['id' => $mine->id]);
    }

    public function test_business_a_cannot_update_group_options_from_business_b(): void
    {
        // Even when the route-bound group belongs to A, an option id supplied in
        // the payload that belongs to B's group must not be touchable.
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'm5@test.local');
        $mine = $this->group(self::A);
        $foreign = $this->group(self::B);
        $foreignOpt = ModifierOption::create(['modifier_group_id' => $foreign->id, 'name' => 'Foreign', 'extra_price' => 5, 'is_active' => true]);
        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/modifiers/groups/{$mine->id}", [
            'name' => 'My Group',
            'options' => [['id' => $foreignOpt->id, 'name' => 'Hacked', 'extra_price' => 99]],
        ])->assertStatus(200);

        // The foreign option must be untouched (syncOptions only touches options
        // whose modifier_group_id matches the route-bound group).
        $this->assertSame('Foreign', $foreignOpt->fresh()->name);
        $this->assertSame('5.00', (string) $foreignOpt->fresh()->extra_price);
    }

    // ---- Payments: business A cannot pay / read payments on B's order ----

    public function test_business_a_cannot_record_payment_on_business_b_order(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'p1@test.local');
        $cashierB = $this->user('cashier', 'p1b@test.local');
        $foreignOrder = $this->orderFor(self::B, $cashierB);
        PaymentMethod::create(['name' => 'Cash', 'code' => 'cash', 'is_cash' => true]);
        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/orders/{$foreignOrder->id}/payments", [
            'payments' => [['method_code' => 'cash', 'amount' => 10]],
        ])->assertStatus(403);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_business_a_cannot_read_business_b_order_payments(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'p2@test.local');
        $cashierB = $this->user('cashier', 'p2b@test.local');
        $foreignOrder = $this->orderFor(self::B, $cashierB);
        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/orders/{$foreignOrder->id}/payments")->assertStatus(403);
    }

    public function test_business_a_can_record_payment_on_own_order(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'p3@test.local');
        $cashierA = $this->user('cashier', 'p3b@test.local');
        $order = $this->orderFor(self::A, $cashierA);
        PaymentMethod::create(['name' => 'Cash', 'code' => 'cash', 'is_cash' => true]);
        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/orders/{$order->id}/payments", [
            'payments' => [['method_code' => 'cash', 'amount' => 100]],
        ])->assertStatus(201);
        $this->assertDatabaseCount('payments', 1);
    }

    // ---- Super Owner is subject to the same active-business scoping ----
    //
    // The GuardsBusinessType trait has no super_owner bypass (consistent with
    // ProductController / CategoryController / OrderController / etc.). A
    // super_owner is scoped to the CURRENTLY ACTIVE business like any other
    // role; they reach another vertical's records only after switching the
    // active business (a separate, deliberate action). So a super_owner in
    // business A must also be blocked from business B's records.

    public function test_super_owner_in_business_a_cannot_show_business_b_deal(): void
    {
        $this->setBusiness(self::A);
        $so = $this->user('super_owner', 'so1@test.local');
        $foreign = $this->deal(self::B);
        Sanctum::actingAs($so);

        $this->getJson("/api/v1/deals/{$foreign->id}")->assertStatus(403);
    }

    public function test_super_owner_in_business_a_cannot_update_business_b_modifier_group(): void
    {
        $this->setBusiness(self::A);
        $so = $this->user('super_owner', 'so2@test.local');
        $foreign = $this->group(self::B);
        Sanctum::actingAs($so);

        $this->putJson("/api/v1/modifiers/groups/{$foreign->id}", ['name' => 'SO Update'])
            ->assertStatus(403);
        $this->assertStringStartsWith('Group-grocery-', $foreign->fresh()->name);
    }

    // ---- Unauthenticated requests are rejected ----

    public function test_unauthenticated_cannot_show_deal(): void
    {
        $this->setBusiness(self::A);
        $deal = $this->deal(self::A);

        $this->getJson("/api/v1/deals/{$deal->id}")->assertStatus(401);
    }

    public function test_unauthenticated_cannot_update_modifier_group(): void
    {
        $this->setBusiness(self::A);
        $group = $this->group(self::A);

        $this->putJson("/api/v1/modifiers/groups/{$group->id}", ['name' => 'X'])->assertStatus(401);
    }

    public function test_unauthenticated_cannot_record_payment(): void
    {
        $this->setBusiness(self::A);
        $cashier = $this->user('cashier', 'u1@test.local');
        $order = $this->orderFor(self::A, $cashier);

        $this->postJson("/api/v1/orders/{$order->id}/payments", [
            'payments' => [['method_code' => 'cash', 'amount' => 10]],
        ])->assertStatus(401);
    }
}
