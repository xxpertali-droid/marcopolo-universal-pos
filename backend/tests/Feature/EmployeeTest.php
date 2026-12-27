<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmployeeTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, array $extra = []): User
    {
        return User::create(array_merge([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@emp.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ], $extra));
    }

    public function test_cashier_can_check_in_and_out(): void
    {
        Sanctum::actingAs($this->user('cashier'));

        $this->postJson('/api/v1/attendance/check-in')
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'present');

        $this->postJson('/api/v1/attendance/check-out')
            ->assertOk()
            ->assertJsonPath('data.check_out', fn ($v) => $v !== null);

        $this->assertDatabaseCount('attendance_records', 1);
    }

    public function test_cannot_check_out_without_check_in(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/attendance/check-out')->assertStatus(422);
    }

    public function test_admin_can_update_employee_fields(): void
    {
        $cashier = $this->user('cashier');
        Sanctum::actingAs($this->user('admin'));

        $this->putJson("/api/v1/employees/{$cashier->id}", [
            'designation' => 'Senior Cashier', 'commission_rate' => 2.5, 'base_salary' => 45000,
        ])->assertOk()
            ->assertJsonPath('data.designation', 'Senior Cashier')
            ->assertJsonPath('data.commission_rate', '2.50');
    }

    public function test_commission_report_computes_from_paid_sales(): void
    {
        $cashier = $this->user('cashier', ['commission_rate' => 2.0]);
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        $product = Product::create([
            'category_id' => $cat->id, 'name' => 'Item', 'sku' => 'ITM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 10, 'purchase_price' => 3, 'stock_quantity' => 50,
            'low_stock_threshold' => 1, 'is_active' => true,
        ]);
        $order = PosOrder::create([
            'order_number' => 'POS-'.substr(md5(uniqid('', true)), 0, 16), 'user_id' => $cashier->id,
            'subtotal' => 1000, 'tax' => 0, 'total' => 1000, 'paid_amount' => 1000,
            'payment_method' => 'card', 'status' => 'paid',
        ]);
        PosOrderItem::create([
            'pos_order_id' => $order->id, 'product_id' => $product->id, 'product_name' => 'Item',
            'unit_price' => 10, 'quantity' => 100, 'line_total' => 1000,
        ]);

        Sanctum::actingAs($this->user('admin'));
        $this->getJson('/api/v1/employees/commission')
            ->assertOk()
            ->assertJsonPath('data.total_commission', '20.00')
            ->assertJsonPath('data.items.0.commission', '20.00')
            ->assertJsonPath('data.items.0.sales_total', '1000.00');
    }

    public function test_cashier_cannot_access_roster(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $this->getJson('/api/v1/employees')->assertStatus(403);
    }

    public function test_roster_only_shows_active_business_type_staff(): void
    {
        // Staff from other verticals must not leak into this roster.
        $this->user('cashier', ['business_type' => 'hotel']);
        $this->user('cashier', ['business_type' => 'grocery']);
        $this->user('cashier', ['business_type' => 'catering']);

        // Active business type is whatever Setting resolves (defaults to retail
        // unless a business_type setting exists). Tag our own staff to match.
        $active = \App\Models\Setting::activeBusinessType();
        $this->user('cashier', ['business_type' => $active]);

        Sanctum::actingAs($this->user('admin', ['business_type' => $active]));
        $this->getJson('/api/v1/employees')
            ->assertOk()
            // Roster includes both admin and cashier roles for the active scope —
            // but NOT the hotel/grocery/catering staff we created above.
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.role', 'cashier');
    }
}
