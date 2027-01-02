<?php

namespace Tests\Feature;

use App\Models\BakeryDiscountRule;
use App\Models\BakerySubstitution;
use App\Models\Branch;
use App\Models\BulkDiscount;
use App\Models\CakeOrder;
use App\Models\Category;
use App\Models\CreditReminder;
use App\Models\Customer;
use App\Models\CustomerPriceList;
use App\Models\Expense;
use App\Models\GiftVoucher;
use App\Models\HotelGuest;
use App\Models\HotelRateRule;
use App\Models\InstallmentPlan;
use App\Models\Inventory;
use App\Models\KitchenStation;
use App\Models\Oven;
use App\Models\PackagingDeposit;
use App\Models\Product;
use App\Models\ProductPriceTier;
use App\Models\ProductionPlan;
use App\Models\Recipe;
use App\Models\RepairJob;
use App\Models\RestaurantReservation;
use App\Models\RestaurantTable;
use App\Models\Rider;
use App\Models\Setting;
use App\Models\ShoppingList;
use App\Models\Supplier;
use App\Models\TailoringOrder;
use App\Models\User;
use App\Models\Warranty;
use App\Models\Wastage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Phase-2 audit regression tests: single-record routes and reference fields
 * must reject records that belong to ANOTHER business type (403) and list
 * endpoints must not leak foreign rows. Every guard uses the shared
 * GuardsBusinessType trait rule: NULL business_type belongs everywhere (safe
 * migration), only an EXPLICIT foreign tag is rejected.
 */
class CrossBusinessSingleRecordGuardTest extends TestCase
{
    use RefreshDatabase;

    private static int $seq = 9000;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('kitchen_display_enabled', true);
        Setting::set('delivery_enabled', true);
        Setting::set('table_service_enabled', true);
    }

    private function admin(): User
    {
        return User::firstOrCreate(
            ['email' => 'admin-guard@example.com'],
            [
                'name' => 'Guard Admin',
                'phone' => '+10000009001',
                'password' => Hash::make('password'),
                'role' => 'admin',
                'status' => 'active',
            ]
        );
    }

    private function setBusiness(string $type): void
    {
        Setting::set('business_type', $type);
    }

    private function product(string $type, array $attrs = []): Product
    {
        $cat = Category::firstOrCreate(
            ['slug' => 'cat-'.$type],
            ['name' => 'Cat '.$type, 'business_type' => $type]
        );
        $seq = ++self::$seq;

        return Product::create(array_merge([
            'category_id' => $cat->id,
            'name' => 'P-'.$type.'-'.$seq,
            'sku' => 'SKU-'.$type.'-'.$seq,
            'barcode' => '89000'.$seq,
            'purchase_price' => 50,
            'selling_price' => 100,
            'stock_quantity' => 10,
            'low_stock_threshold' => 1,
            'is_active' => true,
            'business_type' => $type,
        ], $attrs));
    }

    private function customer(string $type): Customer
    {
        $seq = ++self::$seq;

        return Customer::create([
            'name' => 'C-'.$type.'-'.$seq,
            'phone' => '+12000'.$seq,
            'business_type' => $type,
        ]);
    }

    private function branch(): Branch
    {
        return Branch::firstOrCreate(['name' => 'Main Branch']);
    }

    public function test_bakery_recipe_routes_reject_foreign_recipes_and_scope_index(): void
    {
        $admin = $this->admin();
        $this->setBusiness('bakery');

        $own = Recipe::create(['product_id' => $this->product('bakery')->id, 'name' => 'Own cake', 'yield_qty' => 1]);
        $foreign = Recipe::create(['product_id' => $this->product('grocery')->id, 'name' => 'Foreign cake', 'yield_qty' => 1]);

        $ids = collect($this->actingAs($admin, 'sanctum')->getJson('/api/v1/recipes')->assertOk()->json('data.items'))
            ->pluck('id')->all();
        $this->assertContains($own->id, $ids);
        $this->assertNotContains($foreign->id, $ids);

        $this->actingAs($admin, 'sanctum')->getJson("/api/v1/recipes/{$foreign->id}")->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/recipes/{$foreign->id}", [
            'product_id' => $foreign->product_id, 'name' => 'Hacked', 'yield_qty' => 1,
        ])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/recipes/{$foreign->id}")->assertStatus(403);

        $this->assertSame('Foreign cake', $foreign->fresh()->name);
    }

    public function test_bakery_config_and_plan_routes_reject_foreign_records(): void
    {
        $admin = $this->admin();
        $this->setBusiness('bakery');

        $oven = Oven::create(['name' => 'Foreign oven', 'business_type' => 'grocery']);
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/bakery/ovens/{$oven->id}", ['name' => 'Hacked'])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/bakery/ovens/{$oven->id}")->assertStatus(403);
        $this->assertDatabaseHas('ovens', ['id' => $oven->id, 'name' => 'Foreign oven']);

        $foreignProduct = $this->product('grocery');
        $rule = BakeryDiscountRule::create([
            'product_id' => $foreignProduct->id,
            'discount_percent' => 10,
            'applies_after_time' => '18:00:00',
            'business_type' => 'grocery',
        ]);
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/bakery/discount-rules/{$rule->id}", [
            'product_id' => $foreignProduct->id, 'discount_percent' => 20,
        ])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/bakery/discount-rules/{$rule->id}")->assertStatus(403);

        $plan = ProductionPlan::create(['plan_date' => '2027-01-05', 'status' => 'draft', 'business_type' => 'grocery']);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/bakery/plans/{$plan->id}/status", ['status' => 'completed'])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/bakery/plans/{$plan->id}/run")->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/bakery/plans/{$plan->id}")->assertStatus(403);
        $this->assertDatabaseHas('production_plans', ['id' => $plan->id]);
    }

    public function test_cake_order_routes_reject_foreign_orders(): void
    {
        $admin = $this->admin();
        $this->setBusiness('bakery');

        $order = CakeOrder::create([
            'order_number' => 'CK-FOREIGN-'.(++self::$seq),
            'customer_name' => 'Foreign Customer',
            'flavour' => 'Chocolate',
            'delivery_date' => '2027-01-10',
            'total_price' => 1000,
            'status' => 'new',
            'business_type' => 'grocery',
        ]);

        $this->actingAs($admin, 'sanctum')->getJson("/api/v1/cake-orders/{$order->id}")->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/cake-orders/{$order->id}", ['customer_name' => 'Hacked'])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/cake-orders/{$order->id}/status", ['status' => 'ready'])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/cake-orders/{$order->id}/payments", ['amount' => 100])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/cake-orders/{$order->id}")->assertStatus(403);

        $this->assertDatabaseHas('cake_orders', ['id' => $order->id, 'customer_name' => 'Foreign Customer', 'status' => 'new']);
    }

    public function test_delivery_rider_routes_reject_foreign_riders(): void
    {
        $admin = $this->admin();
        $this->setBusiness('grocery');

        $rider = Rider::create(['name' => 'Foreign rider', 'phone' => '+1234500', 'business_type' => 'restaurant']);

        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/riders/{$rider->id}", ['name' => 'Hacked'])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/riders/{$rider->id}")->assertStatus(403);
        $this->assertDatabaseHas('riders', ['id' => $rider->id, 'name' => 'Foreign rider']);
    }

    public function test_electronics_routes_reject_foreign_warranty_repair_and_installment(): void
    {
        $admin = $this->admin();
        $this->setBusiness('electronics');

        $foreignProduct = $this->product('retail');

        $warranty = Warranty::create([
            'product_id' => $foreignProduct->id,
            'customer_name' => 'W Foreign',
            'warranty_period_months' => 6,
            'start_date' => '2027-01-01',
            'end_date' => '2027-07-01',
            'status' => 'active',
            'business_type' => 'retail',
        ]);
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/electronics/warranties/{$warranty->id}", ['warranty_period_months' => 12])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/electronics/warranties/{$warranty->id}/claim", ['claim_reason' => 'Broken'])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/electronics/warranties/{$warranty->id}/void")->assertStatus(403);
        $this->assertSame('active', $warranty->fresh()->status);

        $repair = RepairJob::create([
            'job_number' => 'RJ-F-'.(++self::$seq),
            'customer_name' => 'R Foreign',
            'issue_description' => 'No power',
            'business_type' => 'retail',
        ]);
        $this->actingAs($admin, 'sanctum')->getJson("/api/v1/electronics/repairs/{$repair->id}")->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/electronics/repairs/{$repair->id}/status", ['status' => 'completed'])->assertStatus(403);

        $plan = InstallmentPlan::create([
            'plan_number' => 'IP-F-'.(++self::$seq),
            'customer_name' => 'I Foreign',
            'total_amount' => 3000,
            'financed_amount' => 3000,
            'monthly_installment' => 1000,
            'start_date' => '2027-01-01',
            'next_due_date' => '2027-02-01',
            'business_type' => 'retail',
        ]);
        $this->actingAs($admin, 'sanctum')->getJson("/api/v1/electronics/installments/{$plan->id}")->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/electronics/installments/{$plan->id}/status", ['status' => 'cancelled'])->assertStatus(403);
    }

    public function test_employee_and_expense_routes_reject_foreign_records(): void
    {
        $admin = $this->admin();
        $this->setBusiness('retail');

        $foreignEmployee = User::create([
            'name' => 'Foreign Employee',
            'email' => 'foreign-emp@example.com',
            'phone' => '+10000009002',
            'password' => Hash::make('password'),
            'role' => 'cashier',
            'status' => 'active',
            'business_type' => 'grocery',
        ]);
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/employees/{$foreignEmployee->id}", ['name' => 'Hacked'])->assertStatus(403);
        $this->assertSame('Foreign Employee', $foreignEmployee->fresh()->name);

        $expense = Expense::create([
            'user_id' => $admin->id,
            'category' => 'Misc',
            'description' => 'Foreign expense',
            'amount' => 50,
            'expense_date' => '2027-01-01',
            'business_type' => 'grocery',
        ]);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/expenses/{$expense->id}")->assertStatus(403);
        $this->assertDatabaseHas('expenses', ['id' => $expense->id]);
    }

    public function test_garments_tailoring_and_voucher_routes_reject_foreign_records(): void
    {
        $admin = $this->admin();
        $this->setBusiness('garments');

        $order = TailoringOrder::create([
            'order_number' => 'TLR-F-'.(++self::$seq),
            'customer_name' => 'Foreign Tailoring',
            'charges' => 500,
            'advance_paid' => 0,
            'balance_due' => 500,
            'status' => 'received',
            'business_type' => 'retail',
        ]);
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/garments/tailoring/{$order->id}", ['customer_name' => 'Hacked'])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/garments/tailoring/{$order->id}/status", ['status' => 'ready'])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/garments/tailoring/{$order->id}/advance", ['amount' => 100])->assertStatus(403);
        $this->assertSame('received', $order->fresh()->status);

        $voucher = GiftVoucher::create([
            'code' => 'GV-F-'.(++self::$seq),
            'original_value' => 1000,
            'balance' => 1000,
            'issued_date' => '2027-01-01',
            'status' => 'active',
            'business_type' => 'retail',
        ]);
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/garments/gift-vouchers/{$voucher->id}/void")->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/garments/gift-vouchers/redeem', [
            'code' => $voucher->code, 'amount' => 100,
        ])->assertStatus(403);
        $this->assertSame('active', $voucher->fresh()->status);
        $this->assertEquals(1000, (float) $voucher->fresh()->balance);
    }

    public function test_hotel_rate_rule_routes_reject_foreign_rules_and_guest_list_is_scoped(): void
    {
        $admin = $this->admin();
        $this->setBusiness('hotel');

        $rule = HotelRateRule::create([
            'business_type' => 'restaurant',
            'room_type' => 'Standard',
            'start_date' => '2027-02-01',
            'end_date' => '2027-02-05',
            'rate' => 5000,
        ]);
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/hotel/rate-rules/{$rule->id}", [
            'room_type' => 'Standard', 'start_date' => '2027-02-01', 'end_date' => '2027-02-05', 'rate' => 6000,
        ])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/hotel/rate-rules/{$rule->id}")->assertStatus(403);
        $this->assertDatabaseHas('hotel_rate_rules', ['id' => $rule->id, 'rate' => 5000]);

        HotelGuest::create(['name' => 'Own Hotel Guest', 'phone' => '+13100000001', 'business_type' => 'hotel']);
        HotelGuest::create(['name' => 'Foreign Guest', 'phone' => '+13100000002', 'business_type' => 'restaurant']);

        $names = collect($this->actingAs($admin, 'sanctum')->getJson('/api/v1/hotel/reports/guest-list')->assertOk()->json('data.items'))
            ->pluck('name')->all();
        $this->assertContains('Own Hotel Guest', $names);
        $this->assertNotContains('Foreign Guest', $names);
    }

    public function test_inventory_update_and_adjust_reject_foreign_products(): void
    {
        $admin = $this->admin();
        $this->setBusiness('retail');

        $inventory = Inventory::create([
            'branch_id' => $this->branch()->id,
            'product_id' => $this->product('grocery')->id,
            'quantity' => 5,
            'reserved_quantity' => 0,
            'reorder_level' => 1,
        ]);

        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/inventory/{$inventory->id}", ['quantity' => 9])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/inventory/{$inventory->id}/adjust", ['delta' => 1, 'reason' => 'x'])->assertStatus(403);
        $this->assertDatabaseHas('inventory', ['id' => $inventory->id, 'quantity' => 5]);
    }

    public function test_kitchen_station_routes_reject_foreign_stations_and_list_is_scoped(): void
    {
        $admin = $this->admin();
        $this->setBusiness('restaurant');

        KitchenStation::create(['name' => 'Own Grill', 'business_type' => 'restaurant', 'is_active' => true]);
        $foreign = KitchenStation::create(['name' => 'Foreign Bakery Station', 'business_type' => 'bakery', 'is_active' => true]);

        $names = collect($this->actingAs($admin, 'sanctum')->getJson('/api/v1/kitchen/stations')->assertOk()->json('data'))
            ->pluck('name')->all();
        $this->assertContains('Own Grill', $names);
        $this->assertNotContains('Foreign Bakery Station', $names);

        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/kitchen/stations/{$foreign->id}", ['name' => 'Hacked'])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/kitchen/stations/{$foreign->id}")->assertStatus(403);
        $this->assertDatabaseHas('kitchen_stations', ['id' => $foreign->id, 'name' => 'Foreign Bakery Station']);
    }

    public function test_supplier_and_wastage_routes_reject_foreign_records(): void
    {
        $admin = $this->admin();
        $this->setBusiness('retail');

        $supplier = Supplier::create(['name' => 'Foreign Supplier', 'business_type' => 'grocery']);
        $this->actingAs($admin, 'sanctum')->getJson("/api/v1/suppliers/{$supplier->id}")->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/suppliers/{$supplier->id}", ['name' => 'Hacked'])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/suppliers/{$supplier->id}")->assertStatus(403);
        $this->assertSame('Foreign Supplier', $supplier->fresh()->name);

        $this->setBusiness('bakery');
        $wastage = Wastage::create([
            'product_id' => $this->product('grocery')->id,
            'quantity' => 1,
            'reason' => 'Spoiled',
            'entry_date' => '2027-01-01',
            'business_type' => 'grocery',
        ]);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/wastages/{$wastage->id}")->assertStatus(403);
        $this->assertDatabaseHas('wastages', ['id' => $wastage->id]);
    }

    public function test_wholesale_pricing_and_credit_reminder_routes_reject_foreign_records(): void
    {
        $admin = $this->admin();
        $this->setBusiness('wholesale');

        $foreignProduct = $this->product('retail');
        $ownProduct = $this->product('wholesale');
        $foreignCustomer = $this->customer('retail');

        $tier = ProductPriceTier::create([
            'product_id' => $foreignProduct->id,
            'min_quantity' => 10,
            'unit_price' => 90,
            'business_type' => 'retail',
        ]);
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/wholesale/price-tiers/{$tier->id}", ['min_quantity' => 10, 'unit_price' => 80])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/wholesale/price-tiers/{$tier->id}")->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/wholesale/price-tiers', [
            'product_id' => $foreignProduct->id, 'min_quantity' => 10, 'unit_price' => 80,
        ])->assertStatus(403);

        $bulk = BulkDiscount::create([
            'name' => 'Foreign bulk',
            'product_id' => $foreignProduct->id,
            'min_quantity' => 10,
            'discount_percent' => 5,
            'business_type' => 'retail',
        ]);
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/wholesale/bulk-discounts/{$bulk->id}", [
            'name' => 'Hacked', 'min_quantity' => 10, 'discount_percent' => 5,
        ])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/wholesale/bulk-discounts/{$bulk->id}")->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/wholesale/bulk-discounts', [
            'name' => 'New bulk', 'product_id' => $foreignProduct->id, 'min_quantity' => 10, 'discount_percent' => 5,
        ])->assertStatus(403);

        $list = CustomerPriceList::create([
            'customer_id' => $foreignCustomer->id,
            'product_id' => $foreignProduct->id,
            'unit_price' => 90,
        ]);
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/wholesale/customer-price-lists/{$list->id}", [
            'customer_id' => $foreignCustomer->id, 'unit_price' => 85,
        ])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/wholesale/customer-price-lists/{$list->id}")->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/wholesale/customer-price-lists', [
            'customer_id' => $foreignCustomer->id, 'product_id' => $ownProduct->id, 'unit_price' => 85,
        ])->assertStatus(403);

        $listedIds = collect($this->actingAs($admin, 'sanctum')->getJson('/api/v1/wholesale/customer-price-lists')->assertOk()->json('data'))
            ->pluck('id')->all();
        $this->assertNotContains($list->id, $listedIds);

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/wholesale/price-preview', [
            'customer_id' => $foreignCustomer->id, 'product_id' => $ownProduct->id, 'quantity' => 1,
        ])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/wholesale/price-preview', [
            'product_id' => $foreignProduct->id, 'quantity' => 1,
        ])->assertStatus(403);

        $reminder = CreditReminder::create([
            'customer_id' => $foreignCustomer->id,
            'amount_due' => 1000,
            'due_date' => '2027-01-01',
            'channel' => 'sms',
            'status' => 'pending',
            'business_type' => 'retail',
        ]);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/wholesale/credit/reminders/{$reminder->id}", [
            'status' => 'dismissed',
        ])->assertStatus(403);
        $this->assertSame('pending', $reminder->fresh()->status);
    }

    public function test_order_creation_routes_reject_foreign_references(): void
    {
        $admin = $this->admin();
        $this->setBusiness('retail');

        $foreignProduct = $this->product('grocery');
        $foreignCustomer = $this->customer('grocery');

        // Quotation
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/quotations', [
            'items' => [['product_id' => $foreignProduct->id, 'quantity' => 1, 'unit_price' => 100]],
        ])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/quotations', [
            'customer_id' => $foreignCustomer->id,
            'items' => [['product_id' => $this->product('retail')->id, 'quantity' => 1, 'unit_price' => 100]],
        ])->assertStatus(403);

        // Held order
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/held-orders', [
            'items' => [['product_id' => $foreignProduct->id, 'quantity' => 1]],
        ])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/held-orders', [
            'customer_id' => $foreignCustomer->id,
            'items' => [['product_id' => $this->product('retail')->id, 'quantity' => 1]],
        ])->assertStatus(403);

        // Service order
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/service-orders', [
            'title' => 'Repair', 'customer_id' => $foreignCustomer->id,
        ])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/service-orders', [
            'title' => 'Repair', 'service_product_id' => $foreignProduct->id,
        ])->assertStatus(403);

        // Recurring invoice
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/recurring-invoices', [
            'customer_id' => $foreignCustomer->id, 'title' => 'Monthly', 'schedule' => 'monthly',
            'start_date' => '2027-01-01', 'payment_method' => 'cash',
            'items' => [['product_id' => $this->product('retail')->id, 'quantity' => 1, 'unit_price' => 100]],
        ])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/recurring-invoices', [
            'title' => 'Monthly', 'schedule' => 'monthly',
            'start_date' => '2027-01-01', 'payment_method' => 'cash',
            'items' => [['product_id' => $foreignProduct->id, 'quantity' => 1, 'unit_price' => 100]],
        ])->assertStatus(403);
    }

    public function test_grocery_shopping_list_and_deposit_routes_reject_foreign_records(): void
    {
        $admin = $this->admin();
        $this->setBusiness('grocery');

        $foreignList = ShoppingList::create(['name' => 'Foreign list', 'business_type' => 'retail']);
        $item = $foreignList->items()->create(['product_name' => 'Milk', 'quantity' => 2]);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/grocery/shopping-lists/items/{$item->id}", ['checked' => true])->assertStatus(403);
        $this->assertDatabaseHas('shopping_list_items', ['id' => $item->id, 'checked' => 0]);

        $foreignCustomer = $this->customer('retail');
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/grocery/shopping-lists', [
            'customer_id' => $foreignCustomer->id, 'name' => 'New list',
            'items' => [['product_name' => 'Bread', 'quantity' => 1]],
        ])->assertStatus(403);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/grocery/shopping-lists', [
            'name' => 'New list',
            'items' => [['product_id' => $this->product('retail')->id, 'product_name' => 'Bread', 'quantity' => 1]],
        ])->assertStatus(403);

        $deposit = PackagingDeposit::create([
            'customer_id' => $foreignCustomer->id,
            'deposit_packaging_id' => \App\Models\DepositPackaging::create(['name' => 'Crate', 'business_type' => 'grocery'])->id,
            'quantity' => 2,
            'deposit_amount' => 200,
            'status' => 'issued',
            'business_type' => 'retail',
            'issued_at' => now(),
        ]);
        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/grocery/deposits/{$deposit->id}/return")->assertStatus(403);
        $this->assertSame('issued', $deposit->fresh()->status);
    }

    public function test_restaurant_layout_scopes_upcoming_reservations_to_active_business(): void
    {
        $admin = $this->admin();
        $this->setBusiness('restaurant');

        $ownTable = RestaurantTable::create(['name' => 'T1', 'code' => 'T1-'.(++self::$seq)]);
        $foreignTable = RestaurantTable::create(['name' => 'T2', 'code' => 'T2-'.(self::$seq)]);

        RestaurantReservation::create([
            'restaurant_table_id' => $ownTable->id,
            'guest_name' => 'Own Reservation',
            'reserved_at' => now()->addHour(),
            'status' => 'reserved',
            'business_type' => 'restaurant',
        ]);
        RestaurantReservation::create([
            'restaurant_table_id' => $foreignTable->id,
            'guest_name' => 'Foreign Reservation',
            'reserved_at' => now()->addHour(),
            'status' => 'reserved',
            'business_type' => 'hotel',
        ]);

        $body = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/restaurant/layout')->assertOk()->getContent();
        $this->assertStringContainsString('Own Reservation', $body);
        $this->assertStringNotContainsString('Foreign Reservation', $body);
    }
}
