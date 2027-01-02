<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\RecurringInvoice;
use App\Models\Setting;
use App\Models\User;
use App\Services\RecurringInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * GENERAL business vertical — flexible service & billing engine.
 *
 * Covers service orders (fixed / hourly / recurring), recurring invoices
 * (self-generating schedules) and custom fields (user-defined data). All are
 * gated by the general vertical's modules, are business-scoped, and never
 * deduct physical inventory for a service line (only a tracked product line
 * does). Financial totals are always computed server-side.
 */
class GeneralBusinessVerticalTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role),
            'email' => $role.'@general.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function setBusiness(string $type): void
    {
        Setting::set('business_type', $type);
    }

    private function product(float $price = 10.00, int $stock = 50, array $extra = []): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        return Product::create(array_merge([
            'category_id' => $cat->id,
            'name' => 'Item',
            'sku' => 'ITM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => $price,
            'purchase_price' => 3,
            'stock_quantity' => $stock,
            'low_stock_threshold' => 1,
            'is_active' => true,
            'tracks_stock' => true,
        ], $extra));
    }

    private function service(float $price = 50.00): Product
    {
        return $this->product($price, 0, ['tracks_stock' => false, 'name' => 'Consultation']);
    }

    private function customer(): Customer
    {
        return Customer::create(['name' => 'Ali', 'phone' => '+1000111000']);
    }

    // ---- Module gating -----------------------------------------------------

    public function test_general_modules_are_available_only_for_general(): void
    {
        $this->setBusiness('general');
        Sanctum::actingAs($this->user('admin'));

        $this->getJson('/api/v1/service-orders')->assertStatus(200);
        $this->getJson('/api/v1/recurring-invoices')->assertStatus(200);
        $this->getJson('/api/v1/custom-fields')->assertStatus(200);

        // A non-general vertical cannot reach any of the general modules.
        $this->setBusiness('retail');
        $this->getJson('/api/v1/service-orders')->assertStatus(403);
        $this->getJson('/api/v1/recurring-invoices')->assertStatus(403);
        $this->getJson('/api/v1/custom-fields')->assertStatus(403);
    }

    public function test_cashier_cannot_manage_general_modules(): void
    {
        $this->setBusiness('general');
        Sanctum::actingAs($this->user('cashier'));

        $this->postJson('/api/v1/service-orders', ['title' => 'x'])->assertStatus(403);
        $this->postJson('/api/v1/recurring-invoices', [])->assertStatus(403);
        $this->postJson('/api/v1/custom-fields', [])->assertStatus(403);
    }

    // ---- Custom fields -----------------------------------------------------

    public function test_custom_field_crud_and_duplicate_key_rejected(): void
    {
        $this->setBusiness('general');
        Sanctum::actingAs($this->user('admin'));

        $r = $this->postJson('/api/v1/custom-fields', [
            'applies_to' => 'product', 'field_key' => 'batch_no', 'label' => 'Batch No.',
            'field_type' => 'text',
        ]);
        $r->assertStatus(201)->assertJsonPath('data.field_key', 'batch_no');

        $this->getJson('/api/v1/custom-fields')->assertStatus(200)->assertJsonCount(1, 'data');

        // Duplicate key for the same subject is rejected.
        $this->postJson('/api/v1/custom-fields', [
            'applies_to' => 'product', 'field_key' => 'batch_no', 'label' => 'Batch', 'field_type' => 'text',
        ])->assertStatus(422);

        // A different subject may reuse the key.
        $this->postJson('/api/v1/custom-fields', [
            'applies_to' => 'customer', 'field_key' => 'batch_no', 'label' => 'Batch', 'field_type' => 'text',
        ])->assertStatus(201);
    }

    public function test_custom_field_value_validation_and_read(): void
    {
        $this->setBusiness('general');
        Sanctum::actingAs($this->user('admin'));

        $required = $this->postJson('/api/v1/custom-fields', [
            'applies_to' => 'product', 'field_key' => 'serial_ref', 'label' => 'Serial ref',
            'field_type' => 'text', 'is_required' => true,
        ])->json('data.id');

        $select = $this->postJson('/api/v1/custom-fields', [
            'applies_to' => 'product', 'field_key' => 'condition', 'label' => 'Condition',
            'field_type' => 'select', 'options' => ['new', 'used', 'refurbished'],
        ])->json('data.id');

        // Required field cannot be saved blank.
        $this->putJson('/api/v1/custom-fields/values', [
            'subject_type' => 'product', 'subject_id' => 1, 'values' => [['definition_id' => $required, 'value' => '']],
        ])->assertStatus(422);

        // Invalid select value is rejected.
        $this->putJson('/api/v1/custom-fields/values', [
            'subject_type' => 'product', 'subject_id' => 1, 'values' => [['definition_id' => $select, 'value' => 'broken']],
        ])->assertStatus(422);

        // Valid values save and read back.
        $this->putJson('/api/v1/custom-fields/values', [
            'subject_type' => 'product', 'subject_id' => 1,
            'values' => [
                ['definition_id' => $required, 'value' => 'SN-100'],
                ['definition_id' => $select, 'value' => 'new'],
            ],
        ])->assertStatus(200)->assertJsonPath('data.saved.0', $required);

        $this->getJson('/api/v1/custom-fields/values?subject_type=product&subject_id=1')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');
    }

    public function test_custom_field_is_business_scoped(): void
    {
        $this->setBusiness('general');
        Sanctum::actingAs($this->user('admin'));
        $field = $this->postJson('/api/v1/custom-fields', [
            'applies_to' => 'product', 'field_key' => 'tag', 'label' => 'Tag', 'field_type' => 'text',
        ])->json('data.id');

        // A different vertical cannot read or mutate the general vertical's field.
        $this->setBusiness('retail');
        $this->putJson('/api/v1/custom-fields/'.$field, ['label' => 'X'])->assertStatus(403);
    }

    // ---- Service orders ----------------------------------------------------

    public function test_service_order_create_computes_totals_fixed_and_hourly(): void
    {
        $this->setBusiness('general');
        Sanctum::actingAs($this->user('admin'));
        $svc = $this->service(100.00);

        // Fixed-price service.
        $r = $this->postJson('/api/v1/service-orders', [
            'service_product_id' => $svc->id, 'title' => 'Setup', 'service_type' => 'fixed',
            'rate' => 100, 'quantity' => 1,
        ]);
        $r->assertStatus(201);
        $this->assertEquals('100.00', $r->json('data.subtotal'));
        $this->assertEquals('8.75', $r->json('data.tax'));
        $this->assertEquals('108.75', $r->json('data.total'));

        // Hourly service: rate × hours.
        $r2 = $this->postJson('/api/v1/service-orders', [
            'title' => 'Consulting', 'service_type' => 'hourly', 'rate' => 40, 'hours' => 3,
        ]);
        $r2->assertStatus(201);
        $this->assertEquals('120.00', $r2->json('data.subtotal'));
        $this->assertEquals('130.50', $r2->json('data.total'));
    }

    public function test_service_order_convert_invoices_without_deducting_service_stock(): void
    {
        $this->setBusiness('general');
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $svc = $this->service(200.00);
        $cust = $this->customer();

        $id = $this->postJson('/api/v1/service-orders', [
            'customer_id' => $cust->id, 'service_product_id' => $svc->id, 'title' => 'Retainer',
            'service_type' => 'fixed', 'rate' => 200, 'quantity' => 1,
        ])->json('data.id');

        $this->patchJson("/api/v1/service-orders/{$id}/status", ['status' => 'completed'])->assertStatus(200);
        $r = $this->postJson("/api/v1/service-orders/{$id}/convert", ['payment_method' => 'credit']);
        $r->assertStatus(201)->assertJsonPath('data.status', 'paid');

        $orderId = $r->json('data.id');
        $this->assertDatabaseHas('service_orders', ['id' => $id, 'status' => 'invoiced', 'invoiced_order_id' => $orderId]);
        $this->assertDatabaseHas('pos_orders', ['id' => $orderId, 'customer_id' => $cust->id, 'status' => 'paid']);

        // The service is non-inventory: its on-hand stock (0) is untouched and
        // no sale stock adjustment was recorded.
        $this->assertDatabaseHas('products', ['id' => $svc->id, 'stock_quantity' => 0]);
        $this->assertDatabaseMissing('stock_adjustments', ['product_id' => $svc->id]);

        // Credit sale charged the customer ledger (type 'sale').
        $this->assertDatabaseHas('customer_ledger_entries', ['customer_id' => $cust->id, 'type' => 'sale', 'amount' => '217.50']);
    }

    public function test_service_order_convert_deducts_tracked_part_stock(): void
    {
        $this->setBusiness('general');
        Sanctum::actingAs($this->user('admin'));
        $part = $this->product(10.00, 20);
        $cust = $this->customer();

        $id = $this->postJson('/api/v1/service-orders', [
            'customer_id' => $cust->id, 'title' => 'Install', 'service_type' => 'fixed',
            'items' => [
                ['product_id' => $part->id, 'title' => 'Cable', 'quantity' => 2, 'unit_price' => 10],
                ['title' => 'Labour', 'quantity' => 1, 'unit_price' => 50],
            ],
        ])->json('data.id');

        $this->patchJson("/api/v1/service-orders/{$id}/status", ['status' => 'completed'])->assertStatus(200);
        $this->postJson("/api/v1/service-orders/{$id}/convert", ['payment_method' => 'cash'])->assertStatus(201);

        // The tracked part deducts stock; the service line never does.
        $this->assertDatabaseHas('products', ['id' => $part->id, 'stock_quantity' => 18]);
        $this->assertDatabaseHas('stock_adjustments', ['product_id' => $part->id, 'type' => 'sale', 'quantity_change' => -2]);
    }

    public function test_service_order_is_business_scoped(): void
    {
        $this->setBusiness('general');
        Sanctum::actingAs($this->user('admin'));
        $id = $this->postJson('/api/v1/service-orders', [
            'title' => 'Job', 'service_type' => 'fixed', 'rate' => 10, 'quantity' => 1,
        ])->json('data.id');

        $this->setBusiness('retail');
        $this->getJson('/api/v1/service-orders/'.$id)->assertStatus(403);
    }

    // ---- Recurring invoices ------------------------------------------------

    public function test_recurring_invoice_generate_and_advance(): void
    {
        $this->setBusiness('general');
        Sanctum::actingAs($this->user('admin'));
        $cust = $this->customer();
        $svc = $this->service(100.00);

        $id = $this->postJson('/api/v1/recurring-invoices', [
            'customer_id' => $cust->id, 'title' => 'Monthly retainer', 'schedule' => 'monthly',
            'start_date' => now()->toDateString(), 'payment_method' => 'credit',
            'items' => [['product_id' => $svc->id, 'title' => 'Retainer', 'quantity' => 1, 'unit_price' => 100]],
        ])->json('data.id');

        $before = $this->getJson('/api/v1/recurring-invoices/'.$id)->json('data.next_run_date');

        $r = $this->postJson("/api/v1/recurring-invoices/{$id}/generate");
        $r->assertStatus(201);

        // A real invoice (POS order) was generated and charged to the customer.
        $this->assertDatabaseHas('pos_orders', ['customer_id' => $cust->id, 'status' => 'paid']);
        $this->assertDatabaseHas('customer_ledger_entries', ['customer_id' => $cust->id, 'type' => 'sale']);

        // The schedule advanced to the next month.
        $after = $this->getJson('/api/v1/recurring-invoices/'.$id)->json('data.next_run_date');
        $this->assertNotEquals($before, $after);
        $this->assertNotNull($this->getJson('/api/v1/recurring-invoices/'.$id)->json('data.last_generated_at'));
    }

    public function test_recurring_run_due_only_generates_due_and_skips_paused(): void
    {
        $this->setBusiness('general');
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $cust = $this->customer();
        $svc = $this->service(100.00);

        $due = $this->postJson('/api/v1/recurring-invoices', [
            'customer_id' => $cust->id, 'title' => 'Due', 'schedule' => 'monthly',
            'start_date' => now()->subDays(40)->toDateString(), 'payment_method' => 'credit',
            'items' => [['product_id' => $svc->id, 'title' => 'Retainer', 'quantity' => 1, 'unit_price' => 100]],
        ])->json('data.id');

        $future = $this->postJson('/api/v1/recurring-invoices', [
            'customer_id' => $cust->id, 'title' => 'Future', 'schedule' => 'monthly',
            'start_date' => now()->addDays(30)->toDateString(), 'payment_method' => 'credit',
            'items' => [['product_id' => $svc->id, 'title' => 'Retainer', 'quantity' => 1, 'unit_price' => 100]],
        ])->json('data.id');

        // Pause one schedule.
        $this->patchJson("/api/v1/recurring-invoices/{$future}/status", ['status' => 'paused'])->assertStatus(200);

        $count = app(RecurringInvoiceService::class)->runDue('general');
        $this->assertGreaterThanOrEqual(1, $count);

        // The paused/future schedule did not generate; only the due one did.
        $this->assertNotNull(RecurringInvoice::find($due)->last_generated_at);
        $this->assertNull(RecurringInvoice::find($future)->last_generated_at);
    }

    public function test_recurring_monthly_day_of_month_snap(): void
    {
        $this->setBusiness('general');
        $recurring = RecurringInvoice::create([
            'invoice_number' => 'RINV-9999', 'business_type' => 'general', 'title' => 'Rent',
            'schedule' => 'monthly', 'interval' => 1, 'day_of_month' => 31,
            'start_date' => '2026-01-31', 'next_run_date' => '2026-01-31',
            'items' => [['title' => 'Rent', 'quantity' => 1, 'unit_price' => 100]],
            'subtotal' => 100, 'total' => 108.75, 'payment_method' => 'credit', 'status' => 'active',
        ]);

        // January 31 + 1 month snaps to the last day of February.
        $this->assertEquals('2026-02-28', $recurring->computeNextDate('2026-01-31')->toDateString());
    }
}
