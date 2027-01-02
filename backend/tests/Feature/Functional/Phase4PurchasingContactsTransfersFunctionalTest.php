<?php

namespace Tests\Feature\Functional;

use App\Models\BranchStock;
use App\Models\Customer;
use App\Models\Setting;
use App\Models\Supplier;

/**
 * Phase 4 — Purchasing, suppliers, customers, stock transfers (features 11–13, 28).
 */
class Phase4PurchasingContactsTransfersFunctionalTest extends FunctionalTestCase
{
    public function test_purchase_order_partial_receive_full_receive_and_return_flow(): void
    {
        $this->asAdmin();
        $supplier = $this->makeSupplier();
        $product = $this->makeProduct(['stock_quantity' => 5]);

        // Create a PO without receiving: stock untouched, payable recognised.
        $po = $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 2.00]],
            'paid_amount' => 0,
            'reference' => 'FN-PO-1',
            'receive' => false,
        ])->assertStatus(201)
            ->assertJsonPath('data.status', 'partial')
            ->assertJsonPath('data.items.0.received_quantity', 0);

        $purchaseId = $po->json('data.id');
        $itemId = $po->json('data.items.0.id');

        $this->assertSame(5, (int) $product->fresh()->stock_quantity);
        $this->assertEquals('20.00', $supplier->fresh()->payable);

        // Partial receive: only received units enter stock.
        $this->postJson("/api/v1/purchases/{$purchaseId}/receive", [
            'items' => [['id' => $itemId, 'quantity' => 4]],
        ])->assertStatus(200)->assertJsonPath('data.status', 'partial');
        $this->assertSame(9, (int) $product->fresh()->stock_quantity);

        // Over-receive is rejected (only 6 remain).
        $this->postJson("/api/v1/purchases/{$purchaseId}/receive", [
            'items' => [['id' => $itemId, 'quantity' => 7]],
        ])->assertStatus(422);
        $this->assertSame(9, (int) $product->fresh()->stock_quantity);

        // Receive the remainder -> fully received (status stays `partial` while
        // the supplier payable is still unpaid; `received` means received AND paid).
        $this->postJson("/api/v1/purchases/{$purchaseId}/receive", [
            'items' => [['id' => $itemId, 'quantity' => 6]],
        ])->assertStatus(200)->assertJsonPath('data.status', 'partial');
        $this->assertSame(15, (int) $product->fresh()->stock_quantity);

        // Return reverses the received stock and clears the payable.
        $this->postJson("/api/v1/purchases/{$purchaseId}/return")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'returned');
        $this->assertSame(5, (int) $product->fresh()->stock_quantity);
        $this->assertEquals('0.00', $supplier->fresh()->payable);

        // Returning twice is refused.
        $this->postJson("/api/v1/purchases/{$purchaseId}/return")->assertStatus(422);
    }

    public function test_purchase_create_rejects_invalid_input(): void
    {
        $this->asAdmin();
        $product = $this->makeProduct();

        $this->postJson('/api/v1/purchases', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['supplier_id', 'items']);

        $supplier = $this->makeSupplier();
        $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 0, 'unit_cost' => -1]],
        ])->assertStatus(422)->assertJsonValidationErrors(['items.0.quantity', 'items.0.unit_cost']);

        $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => 999999, 'quantity' => 1, 'unit_cost' => 1]],
        ])->assertStatus(422)->assertJsonValidationErrors('items.0.product_id');
    }

    public function test_purchase_endpoints_enforce_permissions_and_404s(): void
    {
        $this->asCashier();
        $supplier = $this->makeSupplier();
        $product = $this->makeProduct();

        $this->getJson('/api/v1/purchases')->assertStatus(403);
        $this->postJson('/api/v1/purchases', [
            'supplier_id' => $supplier->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_cost' => 1]],
        ])->assertStatus(403);

        $this->asAdmin();
        $this->getJson('/api/v1/purchases/999999')->assertStatus(404);
        $this->postJson('/api/v1/purchases/999999/receive', ['items' => []])->assertStatus(404);
        $this->postJson('/api/v1/purchases/999999/return')->assertStatus(404);
    }

    public function test_supplier_crud_payment_and_statement(): void
    {
        $this->asAdmin();

        $this->getJson('/api/v1/suppliers')->assertStatus(200);

        $created = $this->postJson('/api/v1/suppliers', [
            'name' => 'Functional Supplier Co',
            'phone' => $this->uniquePhone(),
        ])->assertStatus(201);
        $id = $created->json('data.id');

        // Invalid input.
        $this->postJson('/api/v1/suppliers', [])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/suppliers', ['name' => 'Bad Email', 'email' => 'not-an-email'])
            ->assertStatus(422)->assertJsonValidationErrors('email');

        // Update + read back.
        $this->putJson("/api/v1/suppliers/{$id}", ['name' => 'Functional Supplier Renamed'])
            ->assertStatus(200);
        $this->getJson("/api/v1/suppliers/{$id}")
            ->assertStatus(200)
            ->assertJsonPath('data.supplier.name', 'Functional Supplier Renamed');

        // Statement is readable for an empty ledger.
        $this->getJson("/api/v1/suppliers/{$id}/statement")
            ->assertStatus(200)
            ->assertJsonStructure(['success', 'data']);

        // Payment boundary: nothing payable yet -> any payment is refused.
        $this->postJson("/api/v1/suppliers/{$id}/payments", ['amount' => 10])
            ->assertStatus(422);
        $this->postJson("/api/v1/suppliers/{$id}/payments", ['amount' => 0])
            ->assertStatus(422)->assertJsonValidationErrors('amount');

        // Give the supplier a payable via a purchase, then pay it off.
        $product = $this->makeProduct(['stock_quantity' => 0]);
        $this->postJson('/api/v1/purchases', [
            'supplier_id' => $id,
            'items' => [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 4]],
            'paid_amount' => 0,
        ])->assertStatus(201);

        $this->postJson("/api/v1/suppliers/{$id}/payments", ['amount' => 20])->assertStatus(201);
        $this->assertEquals('0.00', Supplier::find($id)->payable);

        // A supplier with purchase history cannot be deleted (FK is RESTRICT);
        // the API refuses cleanly instead of returning a 500.
        $this->deleteJson("/api/v1/suppliers/{$id}")->assertStatus(409);
        $this->assertDatabaseHas('suppliers', ['id' => $id]);

        // A supplier with no history deletes normally.
        $freshId = $this->postJson('/api/v1/suppliers', [
            'name' => 'Disposable Supplier',
            'phone' => $this->uniquePhone(),
        ])->assertStatus(201)->json('data.id');
        $this->deleteJson("/api/v1/suppliers/{$freshId}")->assertStatus(200);
        $this->assertDatabaseMissing('suppliers', ['id' => $freshId]);
    }

    public function test_supplier_cashier_permissions(): void
    {
        $this->asCashier();
        $supplier = $this->makeSupplier();

        // Supplier management is admin-only: a cashier cannot list or mutate.
        $this->getJson('/api/v1/suppliers')->assertStatus(403);
        $this->postJson('/api/v1/suppliers', ['name' => 'Blocked'])->assertStatus(403);
        $this->getJson("/api/v1/suppliers/{$supplier->id}/statement")->assertStatus(403);
        $this->postJson("/api/v1/suppliers/{$supplier->id}/payments", ['amount' => 1])->assertStatus(403);
    }

    public function test_customer_create_validation_and_permissions(): void
    {
        $this->asCashier();

        $this->getJson('/api/v1/customers')->assertStatus(200);

        $created = $this->postJson('/api/v1/customers', [
            'name' => 'Functional Customer',
            'phone' => $this->uniquePhone(),
            'email' => 'fn-customer-'.substr(md5(uniqid('', true)), 0, 6).'@example.com',
        ])->assertStatus(201);
        $id = $created->json('data.id');

        // Invalid input.
        $this->postJson('/api/v1/customers', [])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/customers', ['name' => 'Bad', 'email' => 'nope'])
            ->assertStatus(422)->assertJsonValidationErrors('email');

        // A cashier may create customers but may not edit or delete them.
        $this->putJson("/api/v1/customers/{$id}", ['name' => 'Blocked'])->assertStatus(403);
        $this->deleteJson("/api/v1/customers/{$id}")->assertStatus(403);

        // Admin can edit and delete.
        $this->asAdmin();
        $this->putJson("/api/v1/customers/{$id}", ['name' => 'Functional Customer Renamed'])
            ->assertStatus(200);
        $this->getJson("/api/v1/customers/{$id}")
            ->assertStatus(200)
            ->assertJsonPath('data.customer.name', 'Functional Customer Renamed');
        $this->deleteJson("/api/v1/customers/{$id}")->assertStatus(200);
    }

    public function test_customer_credit_sale_and_payment_boundaries(): void
    {
        Setting::set('tax_rate', '0');
        $this->asAdmin();
        $customer = $this->makeCustomer();
        $product = $this->makeProduct(['selling_price' => 100, 'stock_quantity' => 10]);

        // Udhaar (credit) sale charges the customer's balance.
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method' => 'credit',
            'customer_id' => $customer->id,
        ])->assertStatus(201);

        $this->assertEquals('100.00', Customer::find($customer->id)->balance);

        // Overpayment and non-positive amounts are rejected.
        $this->postJson("/api/v1/customers/{$customer->id}/payments", ['amount' => 150])
            ->assertStatus(422);
        $this->postJson("/api/v1/customers/{$customer->id}/payments", ['amount' => 0])
            ->assertStatus(422)->assertJsonValidationErrors('amount');

        // Exact payment settles the balance.
        $this->postJson("/api/v1/customers/{$customer->id}/payments", ['amount' => 100])
            ->assertStatus(201);
        $this->assertEquals('0.00', Customer::find($customer->id)->balance);

        // Statement reflects the ledger.
        $this->getJson("/api/v1/customers/{$customer->id}/statement")
            ->assertStatus(200)
            ->assertJsonStructure(['success', 'data']);
    }

    public function test_customer_missing_resource_returns_404(): void
    {
        $this->asAdmin();

        $this->getJson('/api/v1/customers/999999')->assertStatus(404);
        $this->postJson('/api/v1/customers/999999/payments', ['amount' => 1])->assertStatus(404);
    }

    public function test_stock_transfer_normal_boundaries_and_permissions(): void
    {
        $this->asAdmin();
        $product = $this->makeProduct(['stock_quantity' => 50]);
        $branchA = $this->makeBranch('Transfer A');
        $branchB = $this->makeBranch('Transfer B');

        // Warehouse -> branch reallocates units (total conserved).
        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id,
            'to_branch_id' => $branchA->id,
            'quantity' => 20,
        ])->assertStatus(201);
        $this->assertSame(50, (int) $product->fresh()->stock_quantity);
        $this->assertSame(20, (int) BranchStock::where('branch_id', $branchA->id)->where('product_id', $product->id)->value('quantity'));

        // Branch -> branch moves the allocation (A: 20 -> 15, B: 0 -> 5).
        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id,
            'from_branch_id' => $branchA->id,
            'to_branch_id' => $branchB->id,
            'quantity' => 5,
        ])->assertStatus(201);
        $this->assertSame(15, (int) BranchStock::where('branch_id', $branchA->id)->where('product_id', $product->id)->value('quantity'));
        $this->assertSame(5, (int) BranchStock::where('branch_id', $branchB->id)->where('product_id', $product->id)->value('quantity'));

        // Transferring more than the source branch holds is refused.
        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id,
            'from_branch_id' => $branchA->id,
            'to_branch_id' => $branchB->id,
            'quantity' => 16,
        ])->assertStatus(422);
        $this->assertSame(15, (int) BranchStock::where('branch_id', $branchA->id)->where('product_id', $product->id)->value('quantity'));

        // Boundaries: same branch, insufficient source, unknown product.
        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id,
            'from_branch_id' => $branchA->id,
            'to_branch_id' => $branchA->id,
            'quantity' => 1,
        ])->assertStatus(422);
        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id,
            'to_branch_id' => $branchB->id,
            'quantity' => 9999,
        ])->assertStatus(422);
        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => 999999,
            'to_branch_id' => $branchB->id,
            'quantity' => 1,
        ])->assertStatus(422);

        // History persists.
        $this->getJson('/api/v1/stock-transfers')
            ->assertStatus(200)
            ->assertJsonStructure(['success', 'data']);

        // Cashier cannot create or list transfers.
        $this->asCashier();
        $this->getJson('/api/v1/stock-transfers')->assertStatus(403);
        $this->postJson('/api/v1/stock-transfers', [
            'product_id' => $product->id,
            'to_branch_id' => $branchB->id,
            'quantity' => 1,
        ])->assertStatus(403);
    }
}
