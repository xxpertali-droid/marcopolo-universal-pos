<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\CustomerLedgerEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomerGroupTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@cg.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function customer(array $extra = []): Customer
    {
        return Customer::create(array_merge(['name' => 'Walk-in', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16), 'balance' => 0], $extra));
    }

    public function test_admin_can_create_group(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $r = $this->postJson('/api/v1/customer-groups', ['name' => 'Wholesale', 'code' => 'wholesale', 'credit_limit' => 50000]);
        $r->assertStatus(201)->assertJsonPath('data.code', 'wholesale');
    }

    public function test_customer_inherits_group_credit_limit(): void
    {
        $group = CustomerGroup::create(['name' => 'Wholesale', 'code' => 'wholesale', 'credit_limit' => 50000]);
        $customer = $this->customer(['group_id' => $group->id]);

        $this->assertSame(50000.0, $customer->effectiveCreditLimit());
    }

    public function test_own_credit_limit_overrides_group(): void
    {
        $group = CustomerGroup::create(['name' => 'Wholesale', 'code' => 'wholesale', 'credit_limit' => 50000]);
        $customer = $this->customer(['group_id' => $group->id, 'credit_limit' => 10000]);

        $this->assertSame(10000.0, $customer->effectiveCreditLimit());
    }

    public function test_over_credit_limit_is_flagged(): void
    {
        $customer = $this->customer(['balance' => 200, 'credit_limit' => 100]);
        $this->assertTrue($customer->isOverCreditLimit());
        $this->assertFalse($this->customer(['balance' => 50, 'credit_limit' => 100])->isOverCreditLimit());
    }

    public function test_statement_returns_ledger_and_totals(): void
    {
        $customer = $this->customer(['credit_limit' => 5000]);
        $customer->charge(300, 'SALE-1', 'Credit sale', null);
        $customer->receivePayment(100, 'PAY-1', 'Payment', null);

        Sanctum::actingAs($this->user('cashier'));
        $r = $this->getJson("/api/v1/customers/{$customer->id}/statement");
        $r->assertOk()
            ->assertJsonPath('data.outstanding', '200.00')
            ->assertJsonPath('data.total_sales', '300.00')
            ->assertJsonPath('data.total_payments', '100.00')
            ->assertJsonCount(2, 'data.entries');
    }

    public function test_loyalty_accrues_on_spend(): void
    {
        $customer = $this->customer();
        $customer->accrueLoyalty(150.50);
        $customer->accrueLoyalty(49.50);

        $this->assertSame('200.00', $customer->fresh()->total_spent);
        $this->assertSame(199, (int) $customer->fresh()->loyalty_points);
    }

    public function test_cashier_cannot_manage_groups(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/customer-groups', ['name' => 'X', 'code' => 'x'])->assertStatus(403);
    }

    public function test_group_list_counts_members_via_group_id(): void
    {
        // Regression: the customers FK is `group_id`, not the default
        // `customer_group_id`; withCount('customers') must not fail.
        $group = CustomerGroup::create(['name' => 'VIP', 'code' => 'vip', 'discount_percent' => 10]);
        $this->customer(['group_id' => $group->id]);
        $this->customer(['group_id' => $group->id]);

        Sanctum::actingAs($this->user('admin'));
        $r = $this->getJson('/api/v1/customer-groups')->assertOk();
        $row = collect($r->json('data'))->firstWhere('id', $group->id);
        $this->assertSame(2, (int) $row['customers_count']);
    }

    public function test_deleting_group_with_members_deactivates_it(): void
    {
        $group = CustomerGroup::create(['name' => 'VIP', 'code' => 'vip']);
        $this->customer(['group_id' => $group->id]);

        Sanctum::actingAs($this->user('admin'));
        $this->deleteJson("/api/v1/customer-groups/{$group->id}")->assertOk();
        $this->assertDatabaseHas('customer_groups', ['id' => $group->id, 'is_active' => 0]);
    }
}
