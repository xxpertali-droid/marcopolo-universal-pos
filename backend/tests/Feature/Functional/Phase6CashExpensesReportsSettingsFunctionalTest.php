<?php

namespace Tests\Feature\Functional;

use App\Models\Setting;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;

/**
 * Phase 6 — Cash management, expenses, reports, settings, import/export,
 * notifications, and additional implemented modules (features 19–21, 24, 25,
 * 29, 30).
 */
class Phase6CashExpensesReportsSettingsFunctionalTest extends FunctionalTestCase
{
    public function test_cash_register_session_lifecycle_and_boundaries(): void
    {
        Setting::set('tax_rate', '0');
        $cashier = $this->makeUser('cashier');
        Sanctum::actingAs($cashier);
        $product = $this->makeProduct(['selling_price' => 50, 'stock_quantity' => 10]);

        // Open shift.
        $rid = $this->postJson('/api/v1/cash-registers/open', ['opening_balance' => 100])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'open')
            ->json('data.id');

        // A cashier cannot hold two open registers at once.
        $this->postJson('/api/v1/cash-registers/open', ['opening_balance' => 50])->assertStatus(422);

        // Cash in / cash out with validation.
        $this->postJson("/api/v1/cash-registers/{$rid}/cash-in", ['amount' => 20, 'reason' => 'Float added'])
            ->assertStatus(201);
        $this->postJson("/api/v1/cash-registers/{$rid}/cash-out", ['amount' => 5, 'reason' => 'Change'])
            ->assertStatus(201);
        $this->postJson("/api/v1/cash-registers/{$rid}/cash-in", ['amount' => 0, 'reason' => 'Bad'])
            ->assertStatus(422);

        // A cash sale is linked to the open register.
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(201);
        $this->getJson('/api/v1/cash-registers/current')
            ->assertStatus(200)
            ->assertJsonPath('data.id', $rid)
            ->assertJsonPath('data.cash_in', '20.00');

        // Another cashier cannot close this register.
        Sanctum::actingAs($this->makeUser('cashier'));
        $this->postJson("/api/v1/cash-registers/{$rid}/close", ['actual_balance' => 165])->assertStatus(403);

        // Owner closes: expected = 100 + 50 + 20 - 5 = 165, variance 0.
        Sanctum::actingAs($cashier);
        $this->postJson("/api/v1/cash-registers/{$rid}/close", ['actual_balance' => 165])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.expected_balance', '165.00')
            ->assertJsonPath('data.actual_balance', '165.00')
            ->assertJsonPath('data.difference', '0.00');
    }

    public function test_expenses_crud_validation_empty_state_and_permissions(): void
    {
        $this->asAdmin();

        // Empty state.
        $this->getJson('/api/v1/expenses')->assertStatus(200)->assertJsonCount(0, 'data');

        // Invalid input.
        $this->postJson('/api/v1/expenses', ['category' => 'utilities', 'amount' => 0, 'expense_date' => '2027-01-01'])
            ->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->postJson('/api/v1/expenses', ['category' => 'utilities', 'amount' => -10, 'expense_date' => '2027-01-01'])
            ->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->postJson('/api/v1/expenses', ['category' => 'utilities', 'amount' => 10])
            ->assertStatus(422)->assertJsonValidationErrors('expense_date');
        $this->postJson('/api/v1/expenses', ['category' => 'bogus', 'amount' => 10, 'expense_date' => '2027-01-01'])
            ->assertStatus(422)->assertJsonValidationErrors('category');
        $this->postJson('/api/v1/expenses', ['expense_category_id' => 999999, 'amount' => 10, 'expense_date' => '2027-01-01'])
            ->assertStatus(422)->assertJsonValidationErrors('expense_category_id');

        // Normal creation (minimum boundary + typical value).
        $this->postJson('/api/v1/expenses', ['category' => 'utilities', 'amount' => 0.01, 'expense_date' => '2027-01-01'])
            ->assertStatus(201);
        $expenseId = $this->postJson('/api/v1/expenses', [
            'category' => 'rent',
            'description' => 'January rent',
            'amount' => 2500.50,
            'expense_date' => '2027-01-02',
            'reference' => 'RENT-1',
        ])->assertStatus(201)->json('data.id');

        // Persistence + filters.
        $this->getJson('/api/v1/expenses')->assertStatus(200)->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/expenses?category=rent')->assertStatus(200)->assertJsonCount(1, 'data');
        $this->assertDatabaseHas('expenses', ['id' => $expenseId, 'amount' => 2500.5, 'reference' => 'RENT-1']);

        // Delete + 404 on missing.
        $this->deleteJson("/api/v1/expenses/{$expenseId}")->assertStatus(200);
        $this->getJson('/api/v1/expenses')->assertStatus(200)->assertJsonCount(1, 'data');
        $this->deleteJson('/api/v1/expenses/999999')->assertStatus(404);

        // Expense categories: admin creates, cashier can read the list.
        $this->postJson('/api/v1/expense-categories', ['name' => 'Functional Category'])->assertStatus(201);
        $this->asCashier();
        $this->getJson('/api/v1/expense-categories')->assertStatus(200);

        // Cashier is blocked from the expense ledger.
        $this->getJson('/api/v1/expenses')->assertStatus(403);
        $this->postJson('/api/v1/expenses', ['category' => 'rent', 'amount' => 10, 'expense_date' => '2027-01-01'])
            ->assertStatus(403);
    }

    public function test_reports_empty_state_data_and_permissions(): void
    {
        $this->asAdmin();

        $adminReports = [
            '/api/v1/reports/tax',
            '/api/v1/reports/purchases',
            '/api/v1/reports/cashiers',
            '/api/v1/reports/comparison',
            '/api/v1/reports/aging',
            '/api/v1/reports/inventory-turnover',
            '/api/v1/reports/supplier-performance',
            '/api/v1/reports/customer-lifetime-value',
            '/api/v1/reports/profit-loss',
        ];

        // Empty states: every admin report answers cleanly with no data.
        foreach ($adminReports as $url) {
            $this->getJson($url)->assertStatus(200)->assertJsonPath('success', true);
        }
        $this->getJson('/api/v1/stats')->assertStatus(200);

        // A sale shows up in the dashboard and tax report.
        Setting::set('tax_rate', '0.10');
        Sanctum::actingAs($this->makeUser('cashier'));
        $product = $this->makeProduct(['selling_price' => 100, 'stock_quantity' => 5]);
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        $this->asAdmin();
        $tax = $this->getJson('/api/v1/reports/tax?from='.now()->toDateString().'&to='.now()->toDateString())
            ->assertStatus(200);
        $this->assertEquals(10, (float) $tax->json('data.output_tax'));
        $this->getJson('/api/v1/reports/profit-loss?from='.now()->toDateString().'&to='.now()->toDateString())
            ->assertStatus(200)
            ->assertJsonPath('data.order_count', 1);

        // Cashier can see the dashboard but not admin-only reports.
        Sanctum::actingAs($this->makeUser('cashier'));
        $this->getJson('/api/v1/stats')->assertStatus(200);
        foreach ($adminReports as $url) {
            $this->getJson($url)->assertStatus(403);
        }

        // Customer role is blocked from the dashboard too.
        $this->asCustomer();
        $this->getJson('/api/v1/stats')->assertStatus(403);
    }

    public function test_settings_read_update_validation_persistence_and_permissions(): void
    {
        $this->asAdmin();

        $this->getJson('/api/v1/settings/all')->assertStatus(200);

        // Invalid values are rejected.
        $this->putJson('/api/v1/settings', ['tax_rate_percent' => 101])->assertStatus(422);
        $this->putJson('/api/v1/settings', ['receipt_width' => '99'])->assertStatus(422);
        $this->putJson('/api/v1/settings', ['business_type' => 'spaceship'])->assertStatus(422);
        $this->putJson('/api/v1/settings', ['business_email' => 'not-an-email'])->assertStatus(422);
        $this->putJson('/api/v1/settings', ['currency' => 'XYZ'])->assertStatus(422);

        // Valid update persists and reads back.
        $this->putJson('/api/v1/settings', [
            'business_name' => 'Functional Business',
            'business_email' => 'owner@functional.local',
            'currency' => 'PKR',
            'invoice_prefix' => 'FN-',
            'receipt_width' => '80',
            'print_receipt' => true,
            'tax_rate_percent' => 5,
        ])->assertStatus(200)->assertJsonPath('success', true);

        $this->getJson('/api/v1/settings/all')
            ->assertStatus(200)
            ->assertJsonPath('data.business_name', 'Functional Business')
            ->assertJsonPath('data.invoice_prefix', 'FN-')
            ->assertJsonPath('data.receipt_width', '80')
            ->assertJsonPath('data.tax_rate', '0.05');
        $this->assertDatabaseHas('settings', ['key' => 'business_name', 'value' => 'Functional Business']);

        // Cashier may read settings but cannot change them or refresh rates.
        $this->asCashier();
        $this->getJson('/api/v1/settings')->assertStatus(200);
        $this->putJson('/api/v1/settings', ['business_name' => 'Hacked'])->assertStatus(403);
        $this->postJson('/api/v1/settings/refresh-rates')->assertStatus(403);

        // Admin (below super_owner) cannot trigger a rate refresh either.
        $this->asAdmin();
        $this->postJson('/api/v1/settings/refresh-rates')->assertStatus(403);
        $this->assertDatabaseHas('settings', ['key' => 'business_name', 'value' => 'Functional Business']);
    }

    public function test_product_export_import_roundtrip_validation_and_permissions(): void
    {
        $this->asAdmin();
        $this->makeProduct(['name' => 'Exportable Widget', 'selling_price' => 12.5]);

        // Export.
        $export = $this->getJson('/api/v1/products/export')->assertStatus(200);
        $this->assertSame(1, $export->json('data.count'));
        $this->assertStringContainsString('Exportable Widget', $export->json('data.csv'));

        // Import validation: empty payload and wrong file type.
        $this->postJson('/api/v1/products/import', [])->assertStatus(422);
        $this->postJson('/api/v1/products/import', ['rows' => []])->assertStatus(422);
        $badFile = UploadedFile::fake()->create('products.pdf', 10, 'application/pdf');
        $this->post('/api/v1/products/import', ['file' => $badFile], ['Accept' => 'application/json'])
            ->assertStatus(422);

        // Import creates new rows and reports per-row failures.
        $this->makeCategory(['name' => 'Drinks']);
        $r = $this->postJson('/api/v1/products/import', [
            'rows' => [
                ['name' => 'Cola', 'category' => 'Drinks', 'purchase_price' => 40, 'selling_price' => 60, 'stock_quantity' => 20, 'sku' => 'FN-COLA-1'],
                ['name' => 'Juice', 'category' => 'Drinks', 'purchase_price' => 25, 'selling_price' => 40, 'stock_quantity' => 10, 'sku' => 'FN-JUC-1'],
                ['category' => 'Drinks', 'selling_price' => 10],
            ],
        ])->assertStatus(200);
        $this->assertSame(2, $r->json('data.created'));
        $this->assertSame(1, $r->json('data.failed'));
        $this->assertDatabaseHas('products', ['sku' => 'FN-COLA-1', 'stock_quantity' => 20]);

        // Re-importing the same SKU updates instead of duplicating.
        $r = $this->postJson('/api/v1/products/import', [
            'rows' => [
                ['name' => 'Cola', 'category' => 'Drinks', 'purchase_price' => 40, 'selling_price' => 65, 'stock_quantity' => 25, 'sku' => 'FN-COLA-1'],
            ],
        ])->assertStatus(200);
        $this->assertSame(0, $r->json('data.created'));
        $this->assertSame(1, $r->json('data.updated'));
        $this->assertSame(1, \App\Models\Product::where('sku', 'FN-COLA-1')->count());

        // Cashier cannot export or import.
        $this->asCashier();
        $this->getJson('/api/v1/products/export')->assertStatus(403);
        $this->postJson('/api/v1/products/import', ['rows' => [['name' => 'X']]])->assertStatus(403);
    }

    public function test_notifications_lifecycle_isolation_and_preferences(): void
    {
        Setting::set('tax_rate', '0');
        $product = $this->makeProduct(['selling_price' => 100, 'stock_quantity' => 10]);

        // A cashier sale notifies the admin (not the cashier). The admin must
        // exist before the sale — notifications are fanned out at sale time.
        $admin = $this->makeUser('admin');
        $cashier = $this->makeUser('cashier');
        Sanctum::actingAs($cashier);
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(201);
        $this->getJson('/api/v1/notifications/unread-count')
            ->assertStatus(200)
            ->assertJsonPath('data.unread_count', 0);

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/notifications/unread-count')
            ->assertStatus(200)
            ->assertJsonPath('data.unread_count', 1);

        $list = $this->getJson('/api/v1/notifications')->assertStatus(200);
        $this->assertCount(1, $list->json('data.items'));
        $notificationId = $list->json('data.items.0.id');

        // Another user cannot touch the admin's notification.
        Sanctum::actingAs($this->makeUser('manager'));
        $this->patchJson("/api/v1/notifications/{$notificationId}/read")->assertStatus(403);
        $this->deleteJson("/api/v1/notifications/{$notificationId}")->assertStatus(403);

        // Mark one read, then read-all.
        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/notifications/{$notificationId}/read")->assertStatus(200);
        $this->getJson('/api/v1/notifications/unread-count')->assertJsonPath('data.unread_count', 0);

        Sanctum::actingAs($cashier);
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(201);
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/notifications/unread-count')->assertJsonPath('data.unread_count', 1);
        $this->postJson('/api/v1/notifications/read-all')->assertStatus(200);
        $this->getJson('/api/v1/notifications/unread-count')->assertJsonPath('data.unread_count', 0);

        // Delete one, then clear all.
        $secondId = $this->getJson('/api/v1/notifications')->json('data.items.0.id');
        $this->deleteJson("/api/v1/notifications/{$secondId}")->assertStatus(200);
        $this->deleteJson('/api/v1/notifications')->assertStatus(200);
        $this->assertCount(0, $this->getJson('/api/v1/notifications')->json('data.items'));

        // Preferences round-trip + validation.
        $this->getJson('/api/v1/notifications/preferences')
            ->assertStatus(200)
            ->assertJsonStructure(['success', 'data' => ['preferences']]);
        $this->putJson('/api/v1/notifications/preferences', ['sales' => false])
            ->assertStatus(200)
            ->assertJsonPath('data.preferences.sales', false);
        $this->getJson('/api/v1/notifications/preferences')
            ->assertJsonPath('data.preferences.sales', false);
        $this->putJson('/api/v1/notifications/preferences', ['sales' => 'maybe'])->assertStatus(422);
    }

    public function test_additional_modules_gating_and_business_type_isolation(): void
    {
        $this->asAdmin();

        // Retail catalog row is isolated from other verticals.
        Setting::set('business_type', 'retail');
        $retailProduct = $this->makeProduct(['name' => 'Retail Only Item']);
        $retailList = $this->getJson('/api/v1/products?per_page=100')->assertStatus(200);
        $this->assertStringContainsString('Retail Only Item', $retailList->getContent());

        Setting::set('business_type', 'medical');
        $medicalList = $this->getJson('/api/v1/products?per_page=100')->assertStatus(200);
        $this->assertStringNotContainsString('Retail Only Item', $medicalList->getContent());
        $this->assertNotNull($retailProduct->fresh(), 'isolation must hide, not delete, another vertical\'s product');

        // Module gating per vertical: each vertical reaches only its own modules.
        Setting::set('business_type', 'grocery');
        $this->getJson('/api/v1/restaurant-tables')->assertStatus(403);
        $this->getJson('/api/v1/prescriptions')->assertStatus(403);
        $this->getJson('/api/v1/hotel-rooms')->assertStatus(403);
        $this->getJson('/api/v1/catering-events')->assertStatus(403);
        $this->getJson('/api/v1/grocery/reports/movement')->assertStatus(200);

        Setting::set('business_type', 'restaurant');
        $this->getJson('/api/v1/restaurant-tables')->assertStatus(200);
        $this->getJson('/api/v1/prescriptions')->assertStatus(403);

        Setting::set('business_type', 'medical');
        $this->getJson('/api/v1/prescriptions')->assertStatus(200);
        $this->getJson('/api/v1/restaurant-tables')->assertStatus(403);

        Setting::set('business_type', 'hotel');
        $this->getJson('/api/v1/hotel-rooms')->assertStatus(200);

        Setting::set('business_type', 'catering');
        $this->getJson('/api/v1/catering-events')->assertStatus(200);

        Setting::set('business_type', 'bakery');
        $this->getJson('/api/v1/recipes')->assertStatus(200);

        Setting::set('business_type', 'wholesale');
        $this->getJson('/api/v1/wholesale/reports/sales')->assertStatus(200);

        Setting::set('business_type', 'electronics');
        $this->getJson('/api/v1/electronics/reports/serial-stock')->assertStatus(200);

        Setting::set('business_type', 'garments');
        $this->getJson('/api/v1/garments/reports/size-color-sales')->assertStatus(200);

        Setting::set('business_type', 'retail');
    }

    public function test_user_management_crud_rbac_and_validation(): void
    {
        $this->asAdmin();

        $this->getJson('/api/v1/users')->assertStatus(200);

        // Validation.
        $this->postJson('/api/v1/users', [
            'name' => 'Bad Password', 'email' => 'bad-'.substr(md5(uniqid('', true)), 0, 8).'@functional.local',
            'password' => 'short', 'password_confirmation' => 'short', 'role' => 'cashier',
        ])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/v1/users', [
            'name' => 'No Email', 'password' => 'Secret123', 'password_confirmation' => 'Secret123', 'role' => 'cashier',
        ])->assertStatus(422)->assertJsonValidationErrors('email');

        // Admin cannot mint a super_owner (privilege escalation guard).
        $this->postJson('/api/v1/users', [
            'name' => 'Escalated',
            'email' => 'esc-'.substr(md5(uniqid('', true)), 0, 8).'@functional.local',
            'password' => 'Secret123',
            'password_confirmation' => 'Secret123',
            'role' => 'super_owner',
        ])->assertStatus(403);

        // Normal create + duplicate email rejection.
        $email = 'staff-'.substr(md5(uniqid('', true)), 0, 8).'@functional.local';
        $created = $this->postJson('/api/v1/users', [
            'name' => 'Functional Staff',
            'email' => $email,
            'password' => 'Secret123',
            'password_confirmation' => 'Secret123',
            'role' => 'cashier',
        ])->assertStatus(201);
        $userId = $created->json('data.id');
        $this->assertDatabaseHas('users', ['id' => $userId, 'email' => $email, 'role' => 'cashier']);

        $this->postJson('/api/v1/users', [
            'name' => 'Duplicate',
            'email' => $email,
            'password' => 'Secret123',
            'password_confirmation' => 'Secret123',
            'role' => 'cashier',
        ])->assertStatus(422)->assertJsonValidationErrors('email');

        // Update + persistence.
        $this->putJson("/api/v1/users/{$userId}", ['name' => 'Functional Staff Renamed', 'status' => 'inactive'])
            ->assertStatus(200);
        $this->assertDatabaseHas('users', ['id' => $userId, 'name' => 'Functional Staff Renamed', 'status' => 'inactive']);

        // Delete.
        $this->deleteJson("/api/v1/users/{$userId}")->assertStatus(200);
        $this->assertDatabaseMissing('users', ['id' => $userId]);

        // Cashier cannot list or manage users.
        $this->asCashier();
        $this->getJson('/api/v1/users')->assertStatus(403);
        $this->postJson('/api/v1/users', [
            'name' => 'Nope', 'email' => 'nope@functional.local',
            'password' => 'Secret123', 'password_confirmation' => 'Secret123', 'role' => 'cashier',
        ])->assertStatus(403);
    }
}
