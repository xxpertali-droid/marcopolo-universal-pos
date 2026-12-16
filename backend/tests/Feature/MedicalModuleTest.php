<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Doctor;
use App\Models\Prescription;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Medical / Pharmacy vertical: doctor directory, prescription-to-doctor link,
 * and the medical dashboard analytics (all real records, business-scoped).
 */
class MedicalModuleTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@med.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'), 'role' => $role, 'status' => 'active',
        ]);
    }

    private function setMedical(): void
    {
        Setting::set('business_type', 'medical');
    }

    public function test_doctor_crud_and_business_scoping(): void
    {
        $this->setMedical();
        Sanctum::actingAs($this->user('admin'));

        $created = $this->postJson('/api/v1/doctors', [
            'name' => 'Dr. Ayesha', 'registration_no' => 'PMC-1234', 'specialization' => 'Cardiology',
            'hospital' => 'City Hospital', 'phone' => '+923001234567',
        ])->assertStatus(201)->json('data');

        $this->assertSame('Dr. Ayesha', $created['name']);
        $this->assertSame('medical', $created['business_type']);

        // Listed for the active business.
        $this->assertCount(1, $this->getJson('/api/v1/doctors')->assertOk()->json('data.items'));

        // Update.
        $this->putJson("/api/v1/doctors/{$created['id']}", [
            'name' => 'Dr. Ayesha Khan', 'registration_no' => 'PMC-1234', 'specialization' => 'Cardiology',
        ])->assertStatus(200);
        $this->assertSame('Dr. Ayesha Khan', Doctor::find($created['id'])->name);

        // Duplicate registration_no rejected.
        $this->postJson('/api/v1/doctors', [
            'name' => 'Dr. B', 'registration_no' => 'PMC-1234',
        ])->assertStatus(422);
    }

    public function test_doctor_is_business_isolated(): void
    {
        $this->setMedical();
        Sanctum::actingAs($this->user('admin'));
        $doc = Doctor::create(['name' => 'Dr. X', 'business_type' => 'medical']);

        // A non-medical vertical cannot see or mutate the doctor: the route is
        // module-gated OFF for retail (prescriptions module is medical-only), so
        // both read and write are rejected outright (403) — strict isolation.
        Setting::set('business_type', 'retail');
        $this->getJson('/api/v1/doctors')->assertStatus(403);
        $this->putJson("/api/v1/doctors/{$doc->id}", ['name' => 'Dr. Y'])->assertStatus(403);
    }

    public function test_prescription_can_link_a_doctor(): void
    {
        $this->setMedical();
        Sanctum::actingAs($this->user('admin'));
        $product = Product::create([
            'category_id' => Category::create(['name' => 'Med', 'slug' => 'med-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'Panadol', 'sku' => 'PAN-'.substr(md5(uniqid('', true)), 0, 16), 'selling_price' => 50, 'purchase_price' => 30,
            'stock_quantity' => 10, 'business_type' => 'medical',
        ]);
        $doc = Doctor::create(['name' => 'Dr. Ali', 'specialization' => 'ENT', 'business_type' => 'medical']);

        $rx = $this->postJson('/api/v1/prescriptions', [
            'patient_name' => 'Patient', 'doctor_id' => $doc->id,
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertStatus(201)->json('data');

        $this->assertSame('Dr. Ali', $rx['doctor_name']);
        $this->assertSame($doc->id, $rx['doctor_id']);
    }

    public function test_medical_dashboard_stats_from_real_records(): void
    {
        $this->setMedical();
        Sanctum::actingAs($this->user('admin'));
        $product = Product::create([
            'category_id' => Category::create(['name' => 'Med', 'slug' => 'med-'.substr(md5(uniqid('', true)), 0, 16)])->id,
            'name' => 'Panadol', 'sku' => 'PAN-'.substr(md5(uniqid('', true)), 0, 16), 'selling_price' => 50, 'purchase_price' => 30,
            'stock_quantity' => 10, 'business_type' => 'medical', 'expiry_date' => now()->subDay()->toDateString(),
        ]);

        $data = $this->getJson('/api/v1/medical/dashboard')->assertOk()->json('data');
        $this->assertSame(1, $data['kpis']['total_medicines']);
        $this->assertSame(1, $data['kpis']['expired']);
        $this->assertArrayHasKey('today_sales', $data['kpis']);
        $this->assertArrayHasKey('pending_prescriptions', $data['kpis']);
    }
}
