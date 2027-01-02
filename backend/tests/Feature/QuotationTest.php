<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class QuotationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'@quote.local', 'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function product(float $price = 10.00, int $stock = 50): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-'.substr(md5(uniqid('', true)), 0, 16)]);
        return Product::create([
            'category_id' => $cat->id, 'name' => 'Item', 'sku' => 'ITM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => $price, 'purchase_price' => 3, 'stock_quantity' => $stock, 'low_stock_threshold' => 1, 'is_active' => true,
        ]);
    }

    private function quotePayload(Product $p, int $qty = 2, array $extra = []): array
    {
        return array_merge([
            'items' => [['product_id' => $p->id, 'quantity' => $qty, 'unit_price' => 12.00]],
            'discount' => 0,
            'notes' => 'Quote for Ali',
            'valid_until' => '2026-12-31',
        ], $extra);
    }

    public function test_cashier_can_create_quotation_with_totals(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->product();

        $r = $this->postJson('/api/v1/quotations', $this->quotePayload($product, 3, ['discount' => 5]));

        // 3 × 12 = 36 − 5 = 31 taxable; tax 8.75% = 2.7125 → 2.71; total 33.71
        $r->assertStatus(201)
            ->assertJsonPath('data.quotation_number', 'QT-1001')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.subtotal', '36.00')
            ->assertJsonPath('data.discount_amount', '5.00')
            ->assertJsonPath('data.tax', '2.71')
            ->assertJsonPath('data.total', '33.71')
            ->assertJsonPath('data.created_by', 'Cashier');
    }

    public function test_admin_can_convert_quotation_to_order_and_deducts_stock(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $product = $this->product(price: 10.00, stock: 20);
        $customer = Customer::create(['name' => 'Ali', 'phone' => '+1000111000']);

        $id = $this->postJson('/api/v1/quotations', $this->quotePayload($product, 4, [
            'customer_id' => $customer->id, 'customer_name' => 'Ali',
        ]))->json('data.id');

        $this->patchJson("/api/v1/quotations/{$id}/status", ['status' => 'accepted'])->assertStatus(200)->assertJsonPath('data.status', 'accepted');

        $r = $this->postJson("/api/v1/quotations/{$id}/convert", ['payment_method' => 'cash']);
        $r->assertStatus(201)->assertJsonPath('data.status', 'paid');

        $this->assertDatabaseHas('quotations', ['id' => $id, 'status' => 'converted']);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'stock_quantity' => 16]);
        $this->assertDatabaseHas('pos_orders', ['customer_id' => $customer->id, 'status' => 'paid']);
        $this->assertDatabaseHas('pos_order_items', ['product_id' => $product->id, 'quantity' => 4]);
        $this->assertDatabaseHas('stock_adjustments', ['product_id' => $product->id, 'type' => 'sale', 'quantity_change' => -4]);
    }

    public function test_convert_with_credit_charges_customer(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product(price: 10.00);
        $customer = Customer::create(['name' => 'Sara', 'phone' => '+1000111000']);

        $id = $this->postJson('/api/v1/quotations', $this->quotePayload($product, 2, [
            'customer_id' => $customer->id,
        ]))->json('data.id');

        $this->postJson("/api/v1/quotations/{$id}/convert", ['payment_method' => 'credit'])
            ->assertStatus(201);

        $this->assertDatabaseHas('customer_ledger_entries', ['customer_id' => $customer->id, 'type' => 'sale']);
        $this->assertDatabaseHas('customers', ['id' => $customer->id]);
    }

    public function test_convert_rejects_converted_quotation(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $product = $this->product();
        $id = $this->postJson('/api/v1/quotations', $this->quotePayload($product))->json('data.id');

        $this->postJson("/api/v1/quotations/{$id}/convert", ['payment_method' => 'cash'])->assertStatus(201);
        $this->postJson("/api/v1/quotations/{$id}/convert", ['payment_method' => 'cash'])->assertStatus(422);
    }

    public function test_quotation_rejects_empty_items(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/quotations', ['items' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items']);
    }

    public function test_unauthenticated_cannot_access_quotations(): void
    {
        $this->getJson('/api/v1/quotations')->assertStatus(401);
    }
}
