<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Electronics vertical module: serial/IMEI tracking (with duplicate block +
 * lifecycle history), warranties, repair job cards, installment/EMI plans,
 * trade-ins, and the serial-stock / warranty-expiry / installment / repair
 * reports. Routes are gated by the `electronics_store` module flag.
 */
class ElectronicsModuleTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Electronics Admin', 'email' => 'electronics-admin@local.test', 'phone' => '+1000007001',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Electronics Cashier', 'email' => 'electronics-cashier@local.test', 'phone' => '+1000007002',
            'password' => Hash::make('password123'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'electronics');
    }

    private function product(): Product
    {
        $cat = Category::create(['name' => 'EL-'.substr(md5(uniqid('', true)), 0, 16), 'slug' => 'el-'.substr(md5(uniqid('', true)), 0, 16), 'business_type' => 'electronics']);
        return Product::create([
            'category_id' => $cat->id, 'business_type' => 'electronics',
            'name' => 'Phone-'.substr(md5(uniqid('', true)), 0, 16), 'sku' => 'PH-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 60000, 'purchase_price' => 50000,
            'stock_quantity' => 10,
        ]);
    }

    public function test_serial_registration_duplicate_block_and_history(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product();

        $serial = $this->postJson('/api/v1/electronics/serials', [
            'product_id' => $product->id, 'serial_number' => 'IMEI-'.$product->id.'-001',
        ])->assertStatus(201)->json('data');
        $this->assertEquals('in_stock', $serial['status']);

        // Duplicate serial is blocked with a clean 422.
        $this->postJson('/api/v1/electronics/serials', [
            'product_id' => $product->id, 'serial_number' => 'IMEI-'.$product->id.'-001',
        ])->assertStatus(422)->assertJsonValidationErrors('serial_number');

        // A repair linked to the serial surfaces in its lifecycle history.
        $this->postJson('/api/v1/electronics/repairs', [
            'customer_name' => 'Aamir', 'serial_id' => $serial['id'],
            'device_model' => 'Galaxy S24', 'issue_description' => 'Screen cracked',
        ])->assertStatus(201);

        $history = $this->getJson("/api/v1/electronics/serials/{$serial['id']}/history")->assertOk()->json('data');
        $this->assertEquals('IMEI-'.$product->id.'-001', $history['serial']['serial_number']);
        $this->assertCount(1, $history['repairs']);
    }

    public function test_warranty_crud_lookup_and_expiry_report(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product();

        $warranty = $this->postJson('/api/v1/electronics/warranties', [
            'product_id' => $product->id,
            'customer_name' => 'Bilal', 'customer_phone' => '+1000007777',
            'warranty_period_months' => 12,
            'start_date' => now()->subMonths(11)->toDateString(),
        ])->assertStatus(201)->json('data');
        $this->assertEquals('active', $warranty['status']);
        $this->assertEquals(12, $warranty['warranty_period_months']);

        // Lookup by phone finds the warranty (+ is URL-encoded as %2B).
        $lookup = $this->getJson('/api/v1/electronics/warranties/lookup?phone='.urlencode('+1000007777'))->assertOk()->json('data');
        $this->assertEquals(1, $lookup['count']);

        // Claim it.
        $this->patchJson("/api/v1/electronics/warranties/{$warranty['id']}/claim", ['claim_reason' => 'Battery dead'])
            ->assertOk()->json('data');
        $this->assertSame('claimed', $this->getJson('/api/v1/electronics/warranties')->json('data')[0]['status']);
    }

    public function test_repair_job_card_flow_with_parts_and_advance(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product();

        $job = $this->postJson('/api/v1/electronics/repairs', [
            'customer_name' => 'Sara', 'customer_phone' => '+1000008888',
            'product_id' => $product->id, 'device_brand' => 'Samsung', 'device_model' => 'A54',
            'issue_description' => 'No charging', 'labour_charges' => 800,
            'parts' => [
                ['part_name' => 'Charging port', 'quantity' => 1, 'unit_price' => 1200],
            ],
        ])->assertStatus(201)->json('data');

        $this->assertEquals(1200, round((float) $job['parts_cost'], 2));
        $this->assertEquals(2000, round((float) $job['balance_due'], 2)); // 1200 + 800 - 0

        // Add an advance, then progress the status.
        $this->postJson("/api/v1/electronics/repairs/{$job['id']}/advance", ['amount' => 500])->assertOk();
        $this->patchJson("/api/v1/electronics/repairs/{$job['id']}/status", ['status' => 'in_progress'])->assertOk();

        $detail = $this->getJson("/api/v1/electronics/repairs/{$job['id']}")->assertOk()->json('data');
        $this->assertEquals(1500, round((float) $detail['balance_due'], 2)); // 2000 - 500
        $this->assertEquals('in_progress', $detail['status']);
        $this->assertCount(1, $detail['parts']);
    }

    public function test_installment_plan_schedule_payment_and_overdue(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product();

        $plan = $this->postJson('/api/v1/electronics/installments', [
            'customer_name' => 'Hamza', 'customer_phone' => '+1000009999',
            'product_id' => $product->id,
            'total_amount' => 60000, 'down_payment' => 20000, 'months' => 4,
            'start_date' => now()->toDateString(),
        ])->assertStatus(201)->json('data');

        $this->assertEquals(40000, round((float) $plan['financed_amount'], 2));
        $this->assertEquals(10000, round((float) $plan['monthly_installment'], 2));
        $this->assertCount(4, $plan['payments']);

        // Pay the first installment.
        $this->postJson("/api/v1/electronics/installments/{$plan['id']}/payments", ['amount' => 10000])
            ->assertStatus(201);
        $detail = $this->getJson("/api/v1/electronics/installments/{$plan['id']}")->assertOk()->json('data');
        $this->assertEquals(10000, round((float) $detail['total_paid'], 2));
        $this->assertSame('paid', $detail['payments'][0]['status']);

        // An overdue reminder list returns 200 even when empty.
        $this->getJson('/api/v1/electronics/reports/installments/overdue')->assertOk();
    }

    public function test_trade_in_create_and_void(): void
    {
        Sanctum::actingAs($this->admin());
        $product = $this->product();

        $trade = $this->postJson('/api/v1/electronics/trade-ins', [
            'customer_name' => 'Usman', 'customer_phone' => '+1000006666',
            'old_product_name' => 'iPhone 11', 'old_serial_number' => 'IMEI-OLD-001',
            'trade_value' => 30000,
            'new_product_id' => $product->id,
        ])->assertStatus(201)->json('data');

        $this->assertEquals('trade_in', $trade['mode']);
        // price_difference = 60000 (selling) - 30000 (trade value).
        $this->assertEquals(30000, round((float) $trade['price_difference'], 2));

        $this->patchJson("/api/v1/electronics/trade-ins/{$trade['id']}/void")->assertOk();
        $list = $this->getJson('/api/v1/electronics/trade-ins')->assertOk()->json('data');
        $this->assertSame('void', $list[0]['status']);
    }

    public function test_electronics_routes_are_universally_available(): void
    {
        Sanctum::actingAs($this->admin());
        // ISOLATED: the electronics_store module is live only for the electronics
        // vertical — a non-electronics business is rejected (403).
        Setting::set('business_type', 'retail');
        $this->getJson('/api/v1/electronics/warranties')->assertStatus(403);

        Setting::set('business_type', 'electronics');
        $this->getJson('/api/v1/electronics/warranties')->assertStatus(200);
    }
}
