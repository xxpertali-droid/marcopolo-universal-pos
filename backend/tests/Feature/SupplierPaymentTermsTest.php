<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Per-supplier payment terms (`suppliers.payment_terms_days`, default 0).
 *
 * A supplier's negotiated terms become the default `due_date` for purchases that
 * are not given an explicit one: `due_date = purchase_date + payment_terms_days`.
 * Mirrors `customers.credit_due_days`; 0 preserves the historical behaviour of a
 * null due date (due on receipt / no terms negotiated).
 */
class SupplierPaymentTermsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-terms@example.com', 'phone' => '+10000005021',
            'password' => Hash::make('password123'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function supplier(int $terms = 0): Supplier
    {
        return Supplier::create([
            'name' => 'Terms Co.', 'phone' => '+1000111222', 'payment_terms_days' => $terms,
        ]);
    }

    private function product(): Product
    {
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat']);
        return Product::create([
            'category_id' => $cat->id, 'name' => 'Item', 'sku' => 'TRM-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 10, 'purchase_price' => 2, 'stock_quantity' => 5,
            'low_stock_threshold' => 1, 'is_active' => true,
        ]);
    }

    public function test_supplier_can_be_created_with_payment_terms(): void
    {
        Sanctum::actingAs($this->admin());

        $r = $this->postJson('/api/v1/suppliers', [
            'name' => 'Bulk Traders', 'phone' => '+1000111333', 'payment_terms_days' => 30,
        ]);

        $r->assertStatus(201)->assertJsonPath('data.payment_terms_days', 30);
    }

    public function test_supplier_payment_terms_defaults_to_zero(): void
    {
        Sanctum::actingAs($this->admin());

        $r = $this->postJson('/api/v1/suppliers', ['name' => 'Immediate Co.']);

        $r->assertStatus(201)->assertJsonPath('data.payment_terms_days', 0);
    }

    public function test_supplier_payment_terms_can_be_updated(): void
    {
        Sanctum::actingAs($this->admin());
        $id = $this->postJson('/api/v1/suppliers', ['name' => 'Net Co.', 'payment_terms_days' => 0])->json('data.id');

        $this->putJson("/api/v1/suppliers/{$id}", ['name' => 'Net Co.', 'payment_terms_days' => 15])
            ->assertOk()->assertJsonPath('data.payment_terms_days', 15);
    }

    public function test_payment_terms_validation_rejects_out_of_range(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/v1/suppliers', ['name' => 'Bad Co.', 'payment_terms_days' => -1])->assertStatus(422);
        $this->postJson('/api/v1/suppliers', ['name' => 'Bad Co.', 'payment_terms_days' => 4000])->assertStatus(422);
        $this->postJson('/api/v1/suppliers', ['name' => 'Bad Co.', 'payment_terms_days' => 1.5])->assertStatus(422);
    }

    public function test_purchase_due_date_defaults_to_supplier_terms(): void
    {
        Sanctum::actingAs($this->admin());
        $supplier = $this->supplier(terms: 30);
        $product = $this->product();

        $r = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 2.00]],
            'paid_amount' => 0,
            'purchase_date' => '2026-01-10',
        ]);

        $r->assertStatus(201);
        $this->assertDatabaseHas('purchases', ['id' => $r->json('data.id'), 'due_date' => '2026-02-09']);
    }

    public function test_purchase_explicit_due_date_beats_supplier_terms(): void
    {
        Sanctum::actingAs($this->admin());
        $supplier = $this->supplier(terms: 30);
        $product = $this->product();

        $r = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 2.00]],
            'paid_amount' => 0,
            'purchase_date' => '2026-01-10',
            'due_date' => '2026-03-01',
        ]);

        $r->assertStatus(201);
        $this->assertDatabaseHas('purchases', ['id' => $r->json('data.id'), 'due_date' => '2026-03-01']);
    }

    public function test_purchase_with_zero_terms_keeps_null_due_date(): void
    {
        Sanctum::actingAs($this->admin());
        $supplier = $this->supplier(terms: 0);
        $product = $this->product();

        $r = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 2.00]],
            'paid_amount' => 0,
            'purchase_date' => '2026-01-10',
        ]);

        $r->assertStatus(201);
        $this->assertDatabaseHas('purchases', ['id' => $r->json('data.id'), 'due_date' => null]);
    }
}
