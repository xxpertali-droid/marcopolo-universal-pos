<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PrescriptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // The medical (pharmacy) vertical must be active for the prescriptions
        // module routes to pass their module gate.
        \App\Models\Setting::set('business_type', 'medical');
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin', 'email' => 'admin-rx@example.com', 'phone' => '+10000003001',
            'password' => Hash::make('password'), 'role' => 'admin', 'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier', 'email' => 'cashier-rx@example.com', 'phone' => '+10000003002',
            'password' => Hash::make('password'), 'role' => 'cashier', 'status' => 'active',
        ]);
    }

    private function drug(string $name, string $sku, float $price): Product
    {
        $category = Category::firstOrCreate(['name' => 'Medicine', 'slug' => 'medicine']);

        return Product::create([
            'category_id' => $category->id, 'name' => $name, 'sku' => $sku,
            'purchase_price' => $price * 0.6, 'selling_price' => $price,
            'stock_quantity' => 100, 'low_stock_threshold' => 10, 'is_active' => true,
        ]);
    }

    public function test_admin_creates_prescription_with_computed_total(): void
    {
        $paracetamol = $this->drug('Paracetamol', 'PARA', 50);
        $vitamin = $this->drug('Vitamin C', 'VITC', 120);

        $response = $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/prescriptions', [
                'patient_name' => 'Ali Khan',
                'doctor_name' => 'Dr. Fatima',
                'items' => [
                    ['product_id' => $paracetamol->id, 'quantity' => 2],
                    ['product_id' => $vitamin->id, 'quantity' => 1],
                ],
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.total', '220.00') // 2*50 + 1*120
            ->assertJsonPath('data.patient_name', 'Ali Khan');

        $this->assertDatabaseHas('prescriptions', ['patient_name' => 'Ali Khan', 'total' => 220]);
    }

    public function test_cashier_can_list_prescriptions(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/prescriptions', [
                'patient_name' => 'A', 'items' => [['product_id' => $this->drug('X', 'X1', 10)->id, 'quantity' => 1]],
            ]);

        $this->actingAs($this->cashier(), 'sanctum')
            ->getJson('/api/v1/prescriptions')
            ->assertOk()
            ->assertJsonStructure(['data' => ['items', 'meta' => ['total']]]);
    }

    public function test_cashier_cannot_create_prescription(): void
    {
        $this->actingAs($this->cashier(), 'sanctum')
            ->postJson('/api/v1/prescriptions', ['patient_name' => 'A', 'items' => []])
            ->assertStatus(403);
    }

    public function test_requires_items(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson('/api/v1/prescriptions', ['patient_name' => 'A', 'items' => []])
            ->assertStatus(422);
    }
}
