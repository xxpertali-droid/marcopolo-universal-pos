<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Prescription;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Prescription verification workflow (pharmacy): a prescription can be marked
 * verified / rejected / reset by an authorised user, recording who and when.
 */
class PrescriptionVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set('business_type', 'medical');
    }

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@pv.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function prescription(): Prescription
    {
        $product = Product::create([
            'category_id' => Category::create(['name' => 'Med-'.substr(md5(uniqid('', true)), 0, 16), 'slug' => 'm-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'Drug '.substr(md5(uniqid('', true)), 0, 6), 'sku' => 'DR-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 50, 'purchase_price' => 30, 'stock_quantity' => 50, 'low_stock_threshold' => 1, 'is_active' => true,
        ]);

        return Prescription::create([
            'patient_name' => 'Patient X',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'total' => 50,
            'status' => 'awaiting',
            'business_type' => 'medical',
        ]);
    }

    public function test_admin_can_verify_a_prescription(): void
    {
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $rx = $this->prescription();

        $this->patchJson("/api/v1/prescriptions/{$rx->id}/verify", ['verification_status' => 'verified'])
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'verified')
            ->assertJsonPath('data.verified_by', $admin->id);

        $this->assertNotNull($rx->refresh()->verified_at);
        $this->assertTrue($rx->isVerified());
    }

    public function test_admin_can_reject_and_reset_a_prescription(): void
    {
        Sanctum::actingAs($this->user('admin'));
        $rx = $this->prescription();

        $this->patchJson("/api/v1/prescriptions/{$rx->id}/verify", ['verification_status' => 'rejected'])
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'rejected');

        $this->patchJson("/api/v1/prescriptions/{$rx->id}/verify", ['verification_status' => 'unverified'])
            ->assertOk()
            ->assertJsonPath('data.verification_status', 'unverified')
            ->assertJsonPath('data.verified_by', null);
    }

    public function test_cashier_cannot_verify_a_prescription(): void
    {
        Sanctum::actingAs($this->user('cashier'));
        $rx = $this->prescription();

        $this->patchJson("/api/v1/prescriptions/{$rx->id}/verify", ['verification_status' => 'verified'])
            ->assertStatus(403);
    }

    public function test_verification_is_module_gated_for_non_medical_verticals(): void
    {
        $rx = $this->prescription();
        Setting::set('business_type', 'retail');
        Sanctum::actingAs($this->user('admin'));

        $this->patchJson("/api/v1/prescriptions/{$rx->id}/verify", ['verification_status' => 'verified'])
            ->assertStatus(403);
    }
}
