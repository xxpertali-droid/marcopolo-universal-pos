<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\SupplierGroup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SupplierStatementTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@ss.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    public function test_supplier_can_be_grouped(): void
    {
        $group = SupplierGroup::create(['name' => 'Distributor', 'code' => 'distributor']);
        Sanctum::actingAs($this->user('admin'));

        $r = $this->postJson('/api/v1/suppliers', ['name' => 'Fresh Co.', 'phone' => '+1000111222', 'group_id' => $group->id]);
        $r->assertStatus(201)->assertJsonPath('data.group_id', $group->id);
    }

    public function test_admin_can_create_supplier_group(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $this->postJson('/api/v1/supplier-groups', ['name' => 'Local', 'code' => 'local'])->assertStatus(201);
    }

    public function test_supplier_group_list_counts_members_via_group_id(): void
    {
        // Regression: suppliers FK is `group_id`, not the default
        // `supplier_group_id`; withCount('suppliers') must not fail.
        $group = SupplierGroup::create(['name' => 'Distributor', 'code' => 'distributor']);
        Supplier::create(['name' => 'Fresh Co.', 'phone' => '+1000111222', 'group_id' => $group->id]);

        Sanctum::actingAs($this->user('admin'));
        $r = $this->getJson('/api/v1/supplier-groups')->assertOk();
        $row = collect($r->json('data'))->firstWhere('id', $group->id);
        $this->assertSame(1, (int) $row['suppliers_count']);
    }

    public function test_statement_returns_ledger_and_totals(): void
    {
        $admin = $this->user('admin');
        $supplier = Supplier::create(['name' => 'Fresh Co.', 'phone' => '+1000111222', 'payable' => 0]);
        $supplier->addPurchase(500, 'PUR-1', 'Stock', $admin->id);
        $supplier->paySupplier(200, 'PAY-1', 'Payment', $admin->id);

        Sanctum::actingAs($admin);
        $r = $this->getJson("/api/v1/suppliers/{$supplier->id}/statement");
        $r->assertOk()
            ->assertJsonPath('data.outstanding', '300.00')
            ->assertJsonPath('data.total_purchases', '500.00')
            ->assertJsonPath('data.total_payments', '200.00')
            ->assertJsonCount(2, 'data.entries');
    }

    public function test_cashier_cannot_view_supplier_statement(): void
    {
        $supplier = Supplier::create(['name' => 'Fresh Co.', 'phone' => '+1000111222']);
        Sanctum::actingAs($this->user('cashier'));
        $this->getJson("/api/v1/suppliers/{$supplier->id}/statement")->assertStatus(403);
    }
}
