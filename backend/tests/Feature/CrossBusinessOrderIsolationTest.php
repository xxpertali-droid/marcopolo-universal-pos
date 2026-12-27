<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Models\PaymentMethod;
use App\Models\PosOrder;
use App\Models\Prescription;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * M2: Cross-business data isolation on the ORDER path.
 *
 * Business A must never be able to create, read, refund or manipulate an order
 * (or any record it references — customer, product, variant, batch, modifier,
 * deal, prescription, table) that belongs to Business B. Legitimate same-business
 * operations must keep working.
 */
class CrossBusinessOrderIsolationTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'restaurant';
    private const B = 'grocery';

    private function setBusiness(string $type): void
    {
        Setting::set('business_type', $type);
    }

    private function user(string $role = 'cashier', string $email = 'iso@test.local'): User
    {
        return User::create([
            'name' => ucfirst($role).' User',
            'email' => $email,
            'phone' => '+1'.substr(md5($email), 0, 9),
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function category(string $type, string $name = null): Category
    {
        return Category::create([
            'name' => $name ?? 'Cat-'.$type.'-'.substr(md5(uniqid('', true)), 0, 12),
            'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16),
            'business_type' => $type,
        ]);
    }

    private function product(string $type, string $name = null, int $stock = 10, int $price = 100): Product
    {
        return Product::create([
            'category_id' => $this->category($type)->id,
            'name' => $name ?? 'Product-'.$type.'-'.substr(md5(uniqid('', true)), 0, 12),
            'sku' => 'SKU-'.strtoupper(substr($type, 0, 3)).substr(md5(uniqid('', true)), 0, 16),
            'barcode' => '4000000000'.substr(md5(uniqid('', true)), 0, 6),
            'selling_price' => $price,
            'purchase_price' => 50,
            'stock_quantity' => $stock,
            'low_stock_threshold' => 1,
            'is_active' => true,
            'business_type' => $type,
        ]);
    }

    private function customer(string $type, string $name = null): Customer
    {
        return Customer::create([
            'name' => $name ?? 'Customer-'.$type.'-'.substr(md5(uniqid('', true)), 0, 12),
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 9),
            'email' => 'c'.substr(md5(uniqid('', true)), 0, 12).'@test.local',
            'business_type' => $type,
        ]);
    }

    private function orderFor(string $type, User $cashier, array $overrides = []): PosOrder
    {
        $product = $this->product($type);
        return PosOrder::create(array_merge([
            'order_number' => 'ORD-'.substr(md5(uniqid('', true)), 0, 12),
            'user_id' => $cashier->id,
            'branch_id' => $cashier->branch_id,
            'business_type' => $type,
            'subtotal' => 100, 'tax' => 0, 'discount_amount' => 0,
            'total' => 100, 'paid_amount' => 100, 'credit_amount' => 0,
            'payment_method' => 'cash', 'status' => 'paid',
        ], $overrides));
    }

    // ---- Business A cannot use Business B's customer ----

    public function test_business_a_cannot_create_order_with_business_b_customer(): void
    {
        $this->setBusiness(self::A);
        $cashier = $this->user('cashier', 'a@test.local');
        $product = $this->product(self::A);
        $foreignCustomer = $this->customer(self::B);
        Sanctum::actingAs($cashier);

        $r = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
            'customer_id' => $foreignCustomer->id,
        ]);
        $r->assertStatus(422);
        $this->assertStringContainsString('another business type', $r->json('message'));
    }

    public function test_business_a_cannot_credit_sale_against_business_b_customer(): void
    {
        $this->setBusiness(self::A);
        $cashier = $this->user('cashier', 'a2@test.local');
        $product = $this->product(self::A);
        $foreignCustomer = $this->customer(self::B);
        Sanctum::actingAs($cashier);

        // Credit sale (paid_amount 0) requires a customer — must be refused.
        $r = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'credit',
            'customer_id' => $foreignCustomer->id,
        ]);
        $r->assertStatus(422);
        $this->assertStringContainsString('another business type', $r->json('message'));
        // The foreign customer's balance must be untouched.
        $this->assertSame('0.00', $foreignCustomer->fresh()->balance);
    }

    public function test_business_a_cannot_read_or_update_business_b_customer(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'a3@test.local');
        $foreignCustomer = $this->customer(self::B);
        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/customers/{$foreignCustomer->id}")->assertStatus(403);
        $this->putJson("/api/v1/customers/{$foreignCustomer->id}", ['name' => 'Hacked'])->assertStatus(403);
        $this->deleteJson("/api/v1/customers/{$foreignCustomer->id}")->assertStatus(403);
        $this->assertStringStartsWith('Customer-grocery-', $foreignCustomer->fresh()->name);
    }

    public function test_business_a_cannot_list_business_b_customer(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'a4@test.local');
        $foreignCustomer = $this->customer(self::B);
        $mine = $this->customer(self::A);
        Sanctum::actingAs($admin);

        $r = $this->getJson('/api/v1/customers?per_page=100');
        $r->assertStatus(200);
        $ids = collect($r->json('data.items'))->pluck('id')->all();
        $this->assertContains($mine->id, $ids);
        $this->assertNotContains($foreignCustomer->id, $ids);
    }

    public function test_business_a_can_use_untagged_shared_customer(): void
    {
        $this->setBusiness(self::A);
        $cashier = $this->user('cashier', 'a5@test.local');
        $product = $this->product(self::A);
        $shared = Customer::create(['name' => 'Shared', 'phone' => '+1000000000', 'business_type' => null]);
        Sanctum::actingAs($cashier);

        $r = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
            'customer_id' => $shared->id,
        ]);
        $r->assertStatus(201);
    }

    // ---- Business A cannot use Business B's product ----

    public function test_business_a_cannot_sell_business_b_product(): void
    {
        $this->setBusiness(self::A);
        $cashier = $this->user('cashier', 'b@test.local');
        $foreign = $this->product(self::B);
        Sanctum::actingAs($cashier);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $foreign->id, 'quantity' => 1]],
            'payment_method' => 'card',
        ])->assertStatus(422);
    }

    // ---- Business A cannot use Business B's variant ----

    public function test_business_a_cannot_sell_business_b_variant(): void
    {
        $this->setBusiness(self::A);
        $cashier = $this->user('cashier', 'c@test.local');
        $foreign = $this->product(self::B, 'ForeignVar', 10);
        $foreignVariant = ProductVariant::create([
            'product_id' => $foreign->id, 'name' => 'Size-M', 'sku' => 'VAR-'.substr(md5(uniqid('', true)), 0, 10),
            'stock_quantity' => 10, 'price' => 100, 'is_active' => true,
        ]);
        Sanctum::actingAs($cashier);

        $r = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $foreign->id, 'variant_id' => $foreignVariant->id, 'quantity' => 1]],
            'payment_method' => 'card',
        ]);
        $r->assertStatus(422);
    }

    // ---- Business A cannot access Business B's batches ----

    public function test_business_a_cannot_sell_from_business_b_batch(): void
    {
        $this->setBusiness(self::A);
        $cashier = $this->user('cashier', 'd@test.local');
        $foreign = $this->product(self::B, 'ForeignBatch', 10);
        // A batch row makes the product batch-tracked. The sale is refused
        // because the product itself is foreign (the batch is only reachable
        // through its product_id, which is already scoped to the active business).
        $foreign->batches()->create(['batch_number' => 'B-'.substr(md5(uniqid('', true)), 0, 10), 'quantity' => 10, 'expiry_date' => now()->addYear()]);
        Sanctum::actingAs($cashier);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $foreign->id, 'quantity' => 1]],
            'payment_method' => 'card',
        ])->assertStatus(422);
    }

    // ---- Business A cannot use Business B's modifiers ----

    public function test_business_a_cannot_use_business_b_modifier_option(): void
    {
        $this->setBusiness(self::A);
        $cashier = $this->user('cashier', 'e@test.local');
        $mine = $this->product(self::A, 'MyBurger', 10);

        // A modifier group owned by business A, attached to business A's product.
        $myGroup = ModifierGroup::create(['name' => 'A-Size', 'business_type' => self::A, 'is_required' => true, 'is_active' => true]);
        $mine->modifierGroups()->attach($myGroup->id);

        // A modifier option owned by business B (its group is B-owned).
        $foreignGroup = ModifierGroup::create(['name' => 'B-Cheese', 'business_type' => self::B, 'is_required' => true, 'is_active' => true]);
        $foreignOpt = ModifierOption::create(['modifier_group_id' => $foreignGroup->id, 'name' => 'Extra Cheese', 'extra_price' => 5, 'is_active' => true]);

        // The option belongs to a group that is NOT attached to business A's
        // product, so it must be rejected even though its group is active.
        Sanctum::actingAs($cashier);
        $r = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $mine->id, 'quantity' => 1, 'modifiers' => [['option_id' => $foreignOpt->id, 'quantity' => 1]]]],
            'payment_method' => 'card',
        ]);
        $r->assertStatus(422);
    }

    // ---- Business A cannot use Business B's deals ----

    public function test_business_a_cannot_use_business_b_deal(): void
    {
        $this->setBusiness(self::A);
        $cashier = $this->user('cashier', 'f@test.local');
        $product = $this->product(self::A);
        $foreignDeal = Deal::create(['name' => 'B-Combo', 'price' => 10, 'business_type' => self::B, 'is_active' => true]);
        Sanctum::actingAs($cashier);

        $r = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
            'deals' => [['deal_id' => $foreignDeal->id, 'quantity' => 1]],
        ]);
        $r->assertStatus(422);
        $this->assertStringContainsString('deal', strtolower($r->json('message')));
    }

    public function test_business_a_can_use_own_deal(): void
    {
        $this->setBusiness(self::A);
        $cashier = $this->user('cashier', 'f2@test.local');
        $product = $this->product(self::A);
        $deal = Deal::create(['name' => 'A-Combo', 'price' => 10, 'business_type' => self::A, 'is_active' => true]);
        Sanctum::actingAs($cashier);

        $r = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
            'deals' => [['deal_id' => $deal->id, 'quantity' => 1]],
        ]);
        $r->assertStatus(201);
    }

    // ---- Business A cannot manipulate Business B's orders ----

    public function test_business_a_cannot_refund_business_b_order(): void
    {
        $this->setBusiness(self::A);
        $cashierA = $this->user('cashier', 'g@test.local');
        $cashierB = $this->user('cashier', 'g2@test.local');
        $foreignOrder = $this->orderFor(self::B, $cashierB);
        Sanctum::actingAs($cashierA);

        $this->postJson("/api/v1/orders/{$foreignOrder->id}/refund")->assertStatus(403);
    }

    public function test_business_a_cannot_record_payment_on_business_b_order(): void
    {
        $this->setBusiness(self::A);
        $cashierA = $this->user('cashier', 'h@test.local');
        $cashierB = $this->user('cashier', 'h2@test.local');
        $foreignOrder = $this->orderFor(self::B, $cashierB);
        PaymentMethod::create(['name' => 'Cash', 'code' => 'cash', 'is_cash' => true]);
        Sanctum::actingAs($cashierA);

        $this->postJson("/api/v1/orders/{$foreignOrder->id}/payments", [
            'payments' => [['method_code' => 'cash', 'amount' => 10]],
        ])->assertStatus(403);
    }

    public function test_business_a_cannot_split_merge_or_move_business_b_order(): void
    {
        $this->setBusiness(self::A);
        $cashierA = $this->user('cashier', 'i@test.local');
        $cashierB = $this->user('cashier', 'i2@test.local');
        $foreignOrder = $this->orderFor(self::B, $cashierB);
        $target = $this->orderFor(self::B, $cashierB);
        Sanctum::actingAs($cashierA);

        $this->postJson("/api/v1/restaurant/orders/{$foreignOrder->id}/split", ['item_ids' => []])->assertStatus(403);
        $this->postJson("/api/v1/restaurant/orders/{$foreignOrder->id}/merge", ['target_order_id' => $target->id])->assertStatus(403);
        $this->postJson("/api/v1/restaurant/orders/{$foreignOrder->id}/move-items", ['target_order_id' => $target->id, 'item_ids' => []])->assertStatus(403);
    }

    public function test_business_a_cannot_add_items_or_settle_business_b_order(): void
    {
        $this->setBusiness(self::A);
        $cashierA = $this->user('cashier', 'j@test.local');
        $cashierB = $this->user('cashier', 'j2@test.local');
        $foreignOrder = $this->orderFor(self::B, $cashierB, ['status' => 'pending']);
        $product = $this->product(self::A);
        Sanctum::actingAs($cashierA);

        $this->postJson("/api/v1/restaurant/orders/{$foreignOrder->id}/items", [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertStatus(403);
        $this->postJson("/api/v1/restaurant/orders/{$foreignOrder->id}/settle", ['method' => 'cash'])->assertStatus(403);
    }

    public function test_business_a_cannot_mark_served_or_generate_kot_on_business_b_order(): void
    {
        $this->setBusiness(self::A);
        $cashierA = $this->user('cashier', 'k@test.local');
        $cashierB = $this->user('cashier', 'k2@test.local');
        $foreignOrder = $this->orderFor(self::B, $cashierB);
        Sanctum::actingAs($cashierA);

        $this->patchJson("/api/v1/kitchen/tickets/{$foreignOrder->id}/complete")->assertStatus(403);
        $this->postJson("/api/v1/kitchen/orders/{$foreignOrder->id}/kot")->assertStatus(403);
    }

    public function test_business_a_cannot_show_business_b_order(): void
    {
        $this->setBusiness(self::A);
        $cashierA = $this->user('cashier', 'l@test.local');
        $cashierB = $this->user('cashier', 'l2@test.local');
        $foreignOrder = $this->orderFor(self::B, $cashierB);
        Sanctum::actingAs($cashierA);

        $this->getJson("/api/v1/orders/{$foreignOrder->id}")->assertStatus(403);
        $this->getJson("/api/v1/restaurant/orders/{$foreignOrder->id}")->assertStatus(403);
    }

    // ---- Business A cannot use Business B's prescription ----

    public function test_business_a_cannot_dispense_with_business_b_prescription(): void
    {
        $this->setBusiness(self::A);
        $cashier = $this->user('cashier', 'm@test.local');
        $product = $this->product(self::A, 'MyMedicine', 10);
        $foreign = $this->product(self::B, 'ForeignMedicine', 10);
        $rx = Prescription::create([
            'patient_name' => 'Patient', 'status' => 'pending',
            'items' => [['product_id' => $foreign->id, 'quantity' => 1]],
        ]);
        Sanctum::actingAs($cashier);

        $r = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'card',
            'prescription_id' => $rx->id,
        ]);
        $r->assertStatus(422);
        $this->assertStringContainsString('prescription', strtolower($r->json('message')));
    }

    public function test_business_a_cannot_read_update_or_delete_business_b_prescription(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'm2@test.local');
        $foreign = $this->product(self::B, 'ForeignRx', 10);
        $rx = Prescription::create([
            'patient_name' => 'Patient', 'status' => 'pending',
            'items' => [['product_id' => $foreign->id, 'quantity' => 1]],
        ]);
        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/prescriptions/{$rx->id}")->assertStatus(403);
        $this->putJson("/api/v1/prescriptions/{$rx->id}", ['patient_name' => 'Hacked', 'items' => [['product_id' => $foreign->id, 'quantity' => 1]]])->assertStatus(403);
        $this->deleteJson("/api/v1/prescriptions/{$rx->id}")->assertStatus(403);
        $this->assertSame('Patient', $rx->fresh()->patient_name);
    }

    // ---- Legitimate same-business operations keep working ----

    public function test_same_business_order_creation_still_works(): void
    {
        $this->setBusiness(self::A);
        $cashier = $this->user('cashier', 'n@test.local');
        $product = $this->product(self::A);
        $customer = $this->customer(self::A);
        Sanctum::actingAs($cashier);

        $r = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'card',
            'customer_id' => $customer->id,
        ]);
        $r->assertStatus(201);
        $this->assertSame(8, (int) $product->fresh()->stock_quantity);
    }

    public function test_same_business_refund_still_works(): void
    {
        $this->setBusiness(self::A);
        $admin = $this->user('admin', 'o@test.local');
        $cashier = $this->user('cashier', 'o2@test.local');
        $product = $this->product(self::A);
        $customer = $this->customer(self::A);
        Sanctum::actingAs($cashier);

        $orderId = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'card',
            'customer_id' => $customer->id,
        ])->json('data.id');

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/orders/{$orderId}/refund")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'refunded');
        $this->assertSame(10, (int) $product->fresh()->stock_quantity);
    }
}
