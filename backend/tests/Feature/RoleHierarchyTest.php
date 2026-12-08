<?php

namespace Tests\Feature;

use App\Models\PosOrder;
use App\Models\InvoiceSequence;
use App\Models\Setting;
use App\Models\User;
use App\Support\RoleHierarchy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Task 1 + 2: the full role hierarchy and super-owner-only operations.
 *
 * Verifies the middleware enforces the hierarchy server-side (never frontend
 * visibility alone), that every role can/cannot reach what it should, and that
 * only super_owner may change the business type, reset demo data and touch
 * backup configuration. Also verifies the role-grant rules in UserController.
 */
class RoleHierarchyTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst(str_replace('_', ' ', $role)).' User',
            'email' => $role.'-'.uniqid().'@test.local',
            'phone' => '+1'.substr(md5($role.uniqid()), 0, 10),
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    // ---- Hierarchy semantics ------------------------------------------------

    public function test_ranks_are_strictly_ordered(): void
    {
        $this->assertGreaterThan(RoleHierarchy::rank('admin'), RoleHierarchy::rank('super_owner'));
        $this->assertGreaterThan(RoleHierarchy::rank('manager'), RoleHierarchy::rank('admin'));
        $this->assertGreaterThan(RoleHierarchy::rank('staff'), RoleHierarchy::rank('manager'));
        $this->assertGreaterThan(RoleHierarchy::rank('cashier'), RoleHierarchy::rank('staff'));
        $this->assertGreaterThan(RoleHierarchy::rank('restaurant_owner'), RoleHierarchy::rank('cashier'));
        $this->assertGreaterThan(RoleHierarchy::rank('rider'), RoleHierarchy::rank('restaurant_owner'));
        $this->assertGreaterThan(RoleHierarchy::rank('customer'), RoleHierarchy::rank('rider'));
        $this->assertCount(8, RoleHierarchy::all());
    }

    public function test_satisfies_follows_the_hierarchy(): void
    {
        // super_owner satisfies every requirement.
        foreach (RoleHierarchy::all() as $role) {
            $this->assertTrue(RoleHierarchy::satisfies('super_owner', $role));
        }
        // admin satisfies admin and below, never super_owner.
        $this->assertTrue(RoleHierarchy::satisfies('admin', 'admin'));
        $this->assertFalse(RoleHierarchy::satisfies('admin', 'super_owner'));
        // cashier satisfies cashier and below, never staff/manager/admin.
        $this->assertTrue(RoleHierarchy::satisfies('cashier', 'cashier'));
        $this->assertFalse(RoleHierarchy::satisfies('cashier', 'staff'));
        $this->assertFalse(RoleHierarchy::satisfies('cashier', 'admin'));
        // customer satisfies only customer.
        $this->assertTrue(RoleHierarchy::satisfies('customer', 'customer'));
        $this->assertFalse(RoleHierarchy::satisfies('customer', 'rider'));
    }

    public function test_user_is_admin_uses_hierarchy(): void
    {
        $this->assertTrue($this->user('super_owner')->isAdmin());
        $this->assertTrue($this->user('admin')->isAdmin());
        $this->assertFalse($this->user('manager')->isAdmin());
        $this->assertFalse($this->user('cashier')->isAdmin());
        $this->assertTrue($this->user('super_owner')->isSuperOwner());
        $this->assertFalse($this->user('admin')->isSuperOwner());
    }

    public function test_assignment_rules_allow_no_escalation(): void
    {
        // super_owner may assign any role.
        $this->assertCount(8, RoleHierarchy::assignableBy('super_owner'));
        // admin may assign peers + subordinates, never super_owner.
        $this->assertTrue(RoleHierarchy::canAssign('admin', 'admin'));
        $this->assertTrue(RoleHierarchy::canAssign('admin', 'manager'));
        $this->assertTrue(RoleHierarchy::canAssign('admin', 'cashier'));
        $this->assertTrue(RoleHierarchy::canAssign('admin', 'rider'));
        $this->assertFalse(RoleHierarchy::canAssign('admin', 'super_owner'));
        // manager may assign peers + subordinates, never admin/super_owner.
        $this->assertTrue(RoleHierarchy::canAssign('manager', 'manager'));
        $this->assertTrue(RoleHierarchy::canAssign('manager', 'staff'));
        $this->assertFalse(RoleHierarchy::canAssign('manager', 'admin'));
    }

    // ---- Middleware: admin-gated routes ------------------------------------

    public function test_super_owner_can_reach_admin_routes(): void
    {
        $super = $this->user('super_owner');
        Sanctum::actingAs($super);
        $this->getJson('/api/v1/users')->assertOk();
        $this->getJson('/api/v1/audit-logs')->assertOk();
    }

    public function test_admin_can_reach_admin_routes(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/users')->assertOk();
    }

    /**
     * @param  string  $role
     */
    #[DataProvider('nonAdminRoles')]
    public function test_non_admin_roles_are_rejected_from_admin_routes(string $role): void
    {
        $user = $this->user($role);
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/users')->assertStatus(403);
        $this->getJson('/api/v1/audit-logs')->assertStatus(403);
    }

    public static function nonAdminRoles(): array
    {
        return [
            ['manager'], ['staff'], ['cashier'], ['customer'], ['restaurant_owner'], ['rider'],
        ];
    }

    public function test_guest_is_unauthenticated(): void
    {
        $this->getJson('/api/v1/users')->assertStatus(401);
        $this->postJson('/api/v1/orders', [])->assertStatus(401);
    }

    // ---- Middleware: super-owner-only routes --------------------------------

    public function test_only_super_owner_can_reset_demo_data(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/demo/reset')->assertStatus(403);
        $this->postJson('/api/v1/demo/seed')->assertStatus(403);

        $super = $this->user('super_owner');
        Sanctum::actingAs($super);
        // Resetting an empty demo set is a safe no-op; we only assert the gate.
        $this->postJson('/api/v1/demo/reset')->assertStatus(200);
    }

    public function test_only_super_owner_can_change_backup_configuration(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $this->putJson('/api/v1/backups/settings', ['daily_enabled' => true])->assertStatus(403);

        $super = $this->user('super_owner');
        Sanctum::actingAs($super);
        $this->putJson('/api/v1/backups/settings', ['daily_enabled' => false])->assertStatus(200);
    }

    public function test_only_super_owner_can_change_global_business_type(): void
    {
        Setting::set('business_type', 'retail');

        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $this->putJson('/api/v1/settings', ['business_type' => 'restaurant'])
            ->assertStatus(403);

        $super = $this->user('super_owner');
        Sanctum::actingAs($super);
        $this->putJson('/api/v1/settings', ['business_type' => 'restaurant'])
            ->assertStatus(200);

        $this->assertSame('restaurant', Setting::activeBusinessType());
    }

    public function test_only_super_owner_can_refresh_exchange_rates(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/settings/refresh-rates')->assertStatus(403);
    }

    // ---- User management RBAC ----------------------------------------------

    public function test_admin_cannot_create_super_owner(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/users', [
            'name' => 'Would-Be Owner',
            'email' => 'owner-'.uniqid().'@test.local',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'super_owner',
        ])->assertStatus(403);
    }

    public function test_admin_can_create_peer_admin(): void
    {
        // An admin may create a peer admin (historical behaviour) — but never a
        // super_owner (no escalation to the platform-owner role).
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/users', [
            'name' => 'Peer Admin',
            'email' => 'peer-'.uniqid().'@test.local',
            'phone' => '+1'.substr(md5(uniqid()), 0, 10),
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'admin',
        ])->assertStatus(201);
    }

    public function test_super_owner_can_create_any_role(): void
    {
        $super = $this->user('super_owner');
        Sanctum::actingAs($super);
        $this->postJson('/api/v1/users', [
            'name' => 'New Admin',
            'email' => 'newadmin-'.uniqid().'@test.local',
            'phone' => '+1'.substr(md5(uniqid()), 0, 10),
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'admin',
        ])->assertStatus(201);
    }

    public function test_cannot_demote_the_last_super_owner(): void
    {
        $super = $this->user('super_owner');
        Sanctum::actingAs($super);
        $this->putJson('/api/v1/users/'.$super->id, ['role' => 'admin'])
            ->assertStatus(422);
    }

    public function test_admin_cannot_demote_a_super_owner_at_all(): void
    {
        $super = $this->user('super_owner');
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $this->putJson('/api/v1/users/'.$super->id, ['role' => 'manager'])
            ->assertStatus(403);
    }

    public function test_role_field_accepts_the_full_hierarchy(): void
    {
        $super = $this->user('super_owner');
        Sanctum::actingAs($super);
        foreach (['manager', 'staff', 'cashier', 'customer', 'restaurant_owner', 'rider'] as $role) {
            $this->postJson('/api/v1/users', [
                'name' => ucfirst($role),
                'email' => $role.'-'.uniqid().'@test.local',
                'phone' => '+1'.substr(md5($role.uniqid()), 0, 10),
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'role' => $role,
            ])->assertStatus(201);
        }
    }

    // ---- Auth payload exposes the role + super_owner flag -------------------

    public function test_auth_payload_exposes_is_super_owner(): void
    {
        $super = $this->user('super_owner');
        Sanctum::actingAs($super);
        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.role', 'super_owner')
            ->assertJsonPath('data.user.is_super_owner', true);

        $cashier = $this->user('cashier');
        Sanctum::actingAs($cashier);
        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.is_super_owner', false);
    }

    // ---- Invoice numbers are unique and sequence-safe ----------------------

    /**
     * Reset the invoice sequence + POS-% orders so these tests never depend on
     * the state a prior test left behind (order-independent).
     */
    private function resetInvoiceSequence(): void
    {
        \DB::table('invoice_sequences')->where('prefix', 'POS-')->delete();
        PosOrder::where('order_number', 'like', 'POS-%')->delete();
    }

    public function test_consecutive_sales_get_distinct_invoice_numbers(): void
    {
        $this->resetInvoiceSequence();
        Setting::set('tax_rate', (string) Setting::DEFAULT_TAX_RATE);
        $cashier = $this->user('cashier');
        $cat = \App\Models\Category::create(['name' => 'C', 'slug' => 'c-'.uniqid()]);
        $product = \App\Models\Product::create([
            'category_id' => $cat->id, 'name' => 'P', 'sku' => 'S-'.uniqid(),
            'selling_price' => 10, 'purchase_price' => 5, 'stock_quantity' => 100,
            'low_stock_threshold' => 5, 'is_active' => true,
        ]);
        Sanctum::actingAs($cashier);

        $numbers = [];
        for ($i = 0; $i < 5; $i++) {
            $res = $this->postJson('/api/v1/orders', [
                'items' => [['product_id' => $product->id, 'quantity' => 1]],
                'payment_method' => 'card',
            ])->assertStatus(201);
            $numbers[] = $res->json('data.order_number');
        }

        $this->assertCount(5, array_unique($numbers));
        $this->assertSame('POS-1001', $numbers[0]);
        $this->assertSame('POS-1005', $numbers[4]);
    }

    public function test_invoice_sequence_seeds_from_existing_max(): void
    {
        $this->resetInvoiceSequence();
        Setting::set('tax_rate', (string) Setting::DEFAULT_TAX_RATE);
        $cashier = $this->user('cashier');
        // Pre-existing order with a high number.
        PosOrder::create([
            'order_number' => 'POS-9000', 'user_id' => $cashier->id,
            'subtotal' => 1, 'tax' => 0, 'total' => 1, 'paid_amount' => 1,
            'credit_amount' => 0, 'payment_method' => 'cash', 'status' => 'paid',
        ]);
        $cat = \App\Models\Category::create(['name' => 'C', 'slug' => 'c-'.uniqid()]);
        $product = \App\Models\Product::create([
            'category_id' => $cat->id, 'name' => 'P', 'sku' => 'S-'.uniqid(),
            'selling_price' => 10, 'purchase_price' => 5, 'stock_quantity' => 100,
            'low_stock_threshold' => 5, 'is_active' => true,
        ]);
        Sanctum::actingAs($cashier);

        $res = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
        ])->assertStatus(201);

        $this->assertSame('POS-9001', $res->json('data.order_number'));
    }

    public function test_invoice_service_never_repeats_a_number(): void
    {
        $service = app(\App\Services\InvoiceNumberService::class);
        $seen = [];
        for ($i = 0; $i < 50; $i++) {
            $seen[] = $service->next('POS-');
        }
        $this->assertCount(50, array_unique($seen));
    }

    public function test_invoice_service_retries_with_a_fresh_number_on_collision(): void
    {
        $service = app(\App\Services\InvoiceNumberService::class);
        $first = true;
        $completed = [];

        $result = $service->withRetry(function (callable $allocateNumber) use (&$first, &$completed) {
            $number = $allocateNumber();
            if ($first) {
                // Simulate a duplicate order_number on the first attempt.
                $first = false;
                $pdo = new \PDOException('Duplicate entry for key pos_orders_order_number_unique');
                $pdo->errorInfo = ['23000', 1062, 'Duplicate entry'];
                throw new \Illuminate\Database\QueryException('mysql', 'insert into pos_orders', [], $pdo);
            }
            $completed[] = $number;
            return $number;
        });

        // The retried attempt succeeded with a NEW number (the failed one was
        // allocated but never committed, so the sequence advanced past it).
        $this->assertNotSame('', $result);
        $this->assertCount(1, $completed);
        $this->assertNotSame('POS-1001', $completed[0]);
    }
}
