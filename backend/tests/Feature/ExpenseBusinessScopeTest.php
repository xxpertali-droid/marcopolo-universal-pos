<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Expenses must not leak across business types.
 *
 * Before the fix `expenses` had no `business_type` column, so the expense list
 * and the dashboard/P&L totals summed EVERY vertical's expenses — a grocery
 * install saw a restaurant's expenses in its dashboard, and its profit figure
 * was wrong. Expenses are tagged with the active vertical on create; untagged
 * legacy rows still count (the documented safe-migration behaviour).
 */
class ExpenseBusinessScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function user(): User
    {
        return User::create([
            'name' => 'Admin',
            'email' => 'admin-'.substr(md5(uniqid('', true)), 0, 16).'@expense.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'status' => 'active',
        ]);
    }

    private function record(string $description, float $amount): void
    {
        $this->postJson('/api/v1/expenses', [
            'category' => 'other',
            'description' => $description,
            'amount' => $amount,
            'expense_date' => now()->toDateString(),
        ])->assertStatus(201);
    }

    public function test_expenses_are_tagged_with_the_active_business_type(): void
    {
        Sanctum::actingAs($this->user());
        Setting::set('business_type', 'grocery');

        $this->record('Grocery rent', 100);

        $this->assertDatabaseHas('expenses', ['description' => 'Grocery rent', 'business_type' => 'grocery']);
    }

    public function test_expense_list_shows_only_the_active_business_type(): void
    {
        Sanctum::actingAs($this->user());

        Setting::set('business_type', 'grocery');
        $this->record('Grocery rent', 100);
        Setting::set('business_type', 'restaurant');
        $this->record('Restaurant gas bill', 250);

        Setting::set('business_type', 'grocery');
        $items = $this->getJson('/api/v1/expenses')->assertOk()->json('data');
        $descriptions = array_column($items, 'description');
        $this->assertContains('Grocery rent', $descriptions);
        $this->assertNotContains('Restaurant gas bill', $descriptions);

        Setting::set('business_type', 'restaurant');
        $items = $this->getJson('/api/v1/expenses')->assertOk()->json('data');
        $descriptions = array_column($items, 'description');
        $this->assertContains('Restaurant gas bill', $descriptions);
        $this->assertNotContains('Grocery rent', $descriptions);
    }

    public function test_dashboard_expense_totals_exclude_other_verticals(): void
    {
        Sanctum::actingAs($this->user());

        Setting::set('business_type', 'grocery');
        $this->record('Grocery rent', 100);
        Setting::set('business_type', 'restaurant');
        $this->record('Restaurant gas bill', 250);

        Setting::set('business_type', 'grocery');
        $stats = $this->getJson('/api/v1/stats')->assertOk()->json('data');
        // Only the grocery expense counts — never the restaurant's 250.
        $this->assertSame(100.0, (float) $stats['expenses_today']);
    }

    public function test_legacy_untagged_expenses_still_count(): void
    {
        Sanctum::actingAs($this->user());
        Setting::set('business_type', 'grocery');

        // A row created before the tagging migration (no business_type).
        Expense::create([
            'user_id' => $this->user()->id,
            'category' => 'other',
            'description' => 'Legacy expense',
            'amount' => 50,
            'expense_date' => now()->toDateString(),
        ]);
        \Illuminate\Support\Facades\DB::table('expenses')->update(['business_type' => null]);

        $items = $this->getJson('/api/v1/expenses')->assertOk()->json('data');
        $this->assertContains('Legacy expense', array_column($items, 'description'));
    }
}
