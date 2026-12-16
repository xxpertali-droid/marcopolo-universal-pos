<?php

namespace Tests\Feature;

use App\Models\ExpenseCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Expense categories (GET/POST/PUT/DELETE /expense-categories) and the linkage
 * from Expense::store via expense_category_id.
 */
class ExpenseCategoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-ec@test.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    public function test_admin_can_create_and_list_categories(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/expense-categories', [
            'name' => 'Electricity', 'description' => 'Power bills',
        ])->assertStatus(201)->assertJsonPath('data.name', 'Electricity');

        $this->assertDatabaseHas('expense_categories', ['name' => 'Electricity']);

        $r = $this->getJson('/api/v1/expense-categories')->assertOk();
        $this->assertGreaterThanOrEqual(1, $r->json('data.meta.total'));
    }

    public function test_cashier_can_list_but_not_create(): void
    {
        $cashier = $this->user('cashier');
        Sanctum::actingAs($cashier);

        $this->getJson('/api/v1/expense-categories')->assertOk();
        $this->postJson('/api/v1/expense-categories', ['name' => 'Nope'])->assertStatus(403);
    }

    public function test_duplicate_category_name_is_rejected(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);

        ExpenseCategory::create(['name' => 'Rent']);
        $this->postJson('/api/v1/expense-categories', ['name' => 'Rent'])->assertStatus(422);
    }

    public function test_expense_store_links_category_and_syncs_name(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);

        $cat = ExpenseCategory::create(['name' => 'Utilities']);

        $r = $this->postJson('/api/v1/expenses', [
            'expense_category_id' => $cat->id,
            'description' => 'Water bill',
            'amount' => 150.00,
            'expense_date' => now()->toDateString(),
        ]);

        $r->assertStatus(201)
            ->assertJsonPath('data.category', 'Utilities')
            ->assertJsonPath('data.expense_category.id', $cat->id);
        $this->assertDatabaseHas('expenses', ['expense_category_id' => $cat->id, 'category' => 'Utilities']);
    }

    public function test_deleting_category_preserves_expense_history(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);

        $cat = ExpenseCategory::create(['name' => 'Maintenance']);
        $expense = $this->postJson('/api/v1/expenses', [
            'expense_category_id' => $cat->id, 'description' => 'Repair', 'amount' => 40.00,
            'expense_date' => now()->toDateString(),
        ])->json('data');

        $this->deleteJson("/api/v1/expense-categories/{$cat->id}")->assertStatus(200);

        // The expense row survives with its string name; the FK is nulled.
        $this->assertDatabaseHas('expenses', ['id' => $expense['id'], 'category' => 'Maintenance', 'expense_category_id' => null]);
    }

    public function test_expense_with_custom_category_and_id_is_accepted(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);

        // A custom (non-default) category created via the quick-add.
        $cat = $this->postJson('/api/v1/expense-categories', ['name' => 'Electricity'])
            ->assertStatus(201)->json('data');

        // The frontend sends BOTH the custom category string and the id. Before
        // the fix this failed 422 because the string was validated against the
        // hardcoded defaults; now the id wins and the name is taken from it.
        $this->postJson('/api/v1/expenses', [
            'category' => 'Electricity',
            'expense_category_id' => $cat['id'],
            'description' => 'Power bill',
            'amount' => 90.00,
            'expense_date' => now()->toDateString(),
        ])->assertStatus(201)->assertJsonPath('data.category', 'Electricity');
    }

    public function test_guest_is_rejected(): void
    {
        $this->getJson('/api/v1/expense-categories')->assertStatus(401);
    }
}
