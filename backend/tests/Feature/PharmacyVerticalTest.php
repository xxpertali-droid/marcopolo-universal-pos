<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pharmacy vertical completion: reference catalogs, patient profiles, batch
 * lifecycle (manufacturing date, quarantine, cold chain, recall), prescription
 * attachments / refills / dosage records, supplier verification, medicine
 * returns and the medical-only safety gate.
 */
class PharmacyVerticalTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, array $extra = []): User
    {
        return User::create(array_merge([
            'name' => ucfirst($role).' '.substr(md5(uniqid('', true)), 0, 6),
            'email' => $role.'-'.substr(md5(uniqid('', true)), 0, 16).'@pharm.local',
            'phone' => '+1'.substr(md5(uniqid('', true)), 0, 16),
            'password' => Hash::make('password123'),
            'role' => $role,
            'status' => 'active',
        ], $extra));
    }

    private function medical(): void
    {
        Setting::set('business_type', 'medical');
        Setting::flushMemo();
    }

    private function medicine(array $attrs = []): Product
    {
        $stock = (float) ($attrs['stock_quantity'] ?? 0);

        $product = Product::create(array_merge([
            'category_id' => Category::create([
                'name' => 'Med-'.substr(md5(uniqid('', true)), 0, 6),
                'slug' => 'med-'.substr(md5(uniqid('', true)), 0, 16),
                'business_type' => 'medical',
            ])->id,
            'name' => 'Med '.substr(md5(uniqid('', true)), 0, 6),
            'sku' => 'MED-'.substr(md5(uniqid('', true)), 0, 16),
            'selling_price' => 100,
            'purchase_price' => 60,
            'low_stock_threshold' => 1,
            'is_active' => true,
            'business_type' => 'medical',
        ], $attrs, ['stock_quantity' => 0]));

        if ($stock > 0) {
            $product->adjustStock($stock, 'initial', 'seed', null, null);
        }

        return $product->fresh();
    }

    private function batch(Product $product, array $attrs = []): ProductBatch
    {
        $qty = (float) ($attrs['quantity'] ?? 10);
        $batch = ProductBatch::create(array_merge([
            'product_id' => $product->id,
            'batch_number' => 'LOT-'.substr(md5(uniqid('', true)), 0, 6),
            'expiry_date' => now()->addYear()->toDateString(),
            'quantity' => $qty,
        ], $attrs));
        $product->adjustStock($qty, 'restock', 'seed', null, null);

        return $batch;
    }

    // ------------------------------------------------------------------
    // Reference catalogs
    // ------------------------------------------------------------------

    public function test_generic_ingredient_and_dosage_form_crud_and_isolation(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('admin'));

        $generic = $this->postJson('/api/v1/pharmacy/generics', ['name' => 'Paracetamol'])
            ->assertStatus(201)->json('data');
        $this->assertSame('medical', $generic['business_type']);

        $this->postJson('/api/v1/pharmacy/ingredients', ['name' => 'Paracetamol'])
            ->assertStatus(201)->assertJsonPath('data.business_type', 'medical');
        $this->postJson('/api/v1/pharmacy/dosage-forms', ['name' => 'Tablet'])
            ->assertStatus(201)->assertJsonPath('data.business_type', 'medical');

        $this->getJson('/api/v1/pharmacy/generics')->assertOk()
            ->assertJsonPath('data.0.name', 'Paracetamol');

        // Module-gated: a non-medical vertical cannot reach the pharmacy catalog.
        Setting::set('business_type', 'retail');
        Setting::flushMemo();
        $this->getJson('/api/v1/pharmacy/generics')->assertStatus(403);
    }

    public function test_medicine_alternative_and_interaction_reference_data(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('admin'));

        $a = $this->medicine(['name' => 'Panadol', 'generic_name' => 'Paracetamol']);
        $b = $this->medicine(['name' => 'Calpol', 'generic_name' => 'Paracetamol']);

        $this->postJson('/api/v1/pharmacy/alternatives', [
            'product_id' => $a->id,
            'alternative_product_id' => $b->id,
            'source' => 'Formulary 2026',
        ])->assertStatus(201);

        $this->getJson("/api/v1/pharmacy/alternatives?product_id={$a->id}")
            ->assertOk()
            ->assertJsonPath('data.0.alternative.id', $b->id);

        // Same medicine cannot be its own alternative.
        $this->postJson('/api/v1/pharmacy/alternatives', [
            'product_id' => $a->id,
            'alternative_product_id' => $a->id,
        ])->assertStatus(422);

        // Interaction reference pair.
        $this->postJson('/api/v1/pharmacy/interactions', [
            'ingredient_a' => 'Warfarin',
            'ingredient_b' => 'Aspirin',
            'severity' => 'major',
            'description' => 'Increased bleeding risk',
            'source' => 'BNF',
        ])->assertStatus(201);

        $this->getJson('/api/v1/pharmacy/interactions')->assertOk()
            ->assertJsonPath('data.0.severity', 'major');
    }

    // ------------------------------------------------------------------
    // Patients
    // ------------------------------------------------------------------

    public function test_patient_profiles_are_scoped_and_clinical_fields_restricted(): void
    {
        $this->medical();
        $admin = $this->user('admin');
        $cashier = $this->user('cashier');

        Sanctum::actingAs($admin);
        $patient = $this->postJson('/api/v1/pharmacy/patients', [
            'name' => 'Sara Ahmed',
            'phone' => '+923001234567',
            'allergies' => 'Penicillin',
            'medical_notes' => 'Hypertension',
        ])->assertStatus(201)->json('data');

        $this->assertSame('medical', $patient['business_type']);
        $this->assertSame('Penicillin', $patient['allergies']);

        // A cashier reads the counter fields but never the clinical notes.
        Sanctum::actingAs($cashier);
        $list = $this->getJson('/api/v1/pharmacy/patients')->assertOk()->json('data.items');
        $this->assertSame('Sara Ahmed', $list[0]['name']);
        $this->assertArrayNotHasKey('allergies', $list[0]);
        $this->assertArrayNotHasKey('medical_notes', $list[0]);

        // A cashier cannot mutate patient records.
        $this->postJson('/api/v1/pharmacy/patients', ['name' => 'X'])->assertStatus(403);
    }

    public function test_prescription_can_link_a_patient_and_rejects_a_foreign_patient(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('admin'));
        $drug = $this->medicine();

        $patient = Patient::create(['name' => 'Patient', 'business_type' => 'medical']);
        $this->postJson('/api/v1/prescriptions', [
            'patient_name' => 'Patient',
            'patient_id' => $patient->id,
            'items' => [['product_id' => $drug->id, 'quantity' => 1]],
        ])->assertStatus(201)->assertJsonPath('data.patient_id', $patient->id);

        $foreign = Patient::create(['name' => 'Foreign', 'business_type' => 'grocery']);
        $this->postJson('/api/v1/prescriptions', [
            'patient_name' => 'Foreign',
            'patient_id' => $foreign->id,
            'items' => [['product_id' => $drug->id, 'quantity' => 1]],
        ])->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // Batches
    // ------------------------------------------------------------------

    public function test_batch_supports_manufacturing_date_storage_and_selling_price(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('admin'));
        $product = $this->medicine();

        $this->postJson("/api/v1/products/{$product->id}/batches", [
            'batch_number' => 'LOT-MFG',
            'manufacturing_date' => now()->subMonth()->toDateString(),
            'expiry_date' => now()->addYear()->toDateString(),
            'cost_price' => 50,
            'selling_price' => 90,
            'storage_requirement' => '2-8°C',
            'requires_cold_chain' => true,
            'location' => 'Fridge A',
            'quantity' => 10,
        ])->assertStatus(201);

        $batch = ProductBatch::where('batch_number', 'LOT-MFG')->first();
        $this->assertSame('90.00', (string) $batch->selling_price);
        $this->assertTrue($batch->requires_cold_chain);
        $this->assertSame('Fridge A', $batch->location);

        // Manufacturing date after expiry is impossible and rejected.
        $this->postJson("/api/v1/products/{$product->id}/batches", [
            'batch_number' => 'BAD-DATES',
            'manufacturing_date' => now()->addYear()->toDateString(),
            'expiry_date' => now()->subDay()->toDateString(),
            'quantity' => 5,
        ])->assertStatus(422);
    }

    public function test_quarantined_batch_is_never_sold_and_can_be_released(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('admin'));
        $product = $this->medicine();
        $batch = $this->batch($product, ['quantity' => 20]);

        $this->postJson("/api/v1/pharmacy/batches/{$batch->id}/quarantine", ['reason' => 'Cold chain excursion'])
            ->assertOk();

        $this->assertSame(0, (int) $product->refresh()->stock_quantity);
        $this->assertNotNull($batch->fresh()->quarantined_at);

        // A sale cannot draw from the quarantined lot.
        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 5]],
            'payment_method' => 'cash',
        ])->assertStatus(422);

        // Release puts the units back into sellable stock.
        Sanctum::actingAs($this->user('admin'));
        $this->postJson("/api/v1/pharmacy/batches/{$batch->id}/release", ['quantity' => 20])
            ->assertOk();
        $this->assertSame(20, (int) $product->refresh()->stock_quantity);
        $this->assertNull($batch->fresh()->quarantined_at);
    }

    public function test_cold_chain_temperature_out_of_range_quarantines_the_batch(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('admin'));
        $product = $this->medicine(['requires_cold_chain' => true]);
        $batch = $this->batch($product, ['quantity' => 10, 'requires_cold_chain' => true]);

        $res = $this->postJson('/api/v1/pharmacy/temperatures', [
            'location' => 'Fridge A',
            'temperature' => 12,
            'min_allowed' => 2,
            'max_allowed' => 8,
            'product_batch_id' => $batch->id,
        ])->assertStatus(201)->json('data');

        $this->assertFalse($res['record']['in_range']);
        $this->assertSame($batch->id, $res['quarantined_batch_id']);
        $this->assertNotNull($batch->fresh()->quarantined_at);

        // An in-range reading is recorded without quarantining.
        $this->postJson('/api/v1/pharmacy/temperatures', [
            'location' => 'Fridge A',
            'temperature' => 5,
            'min_allowed' => 2,
            'max_allowed' => 8,
        ])->assertStatus(201)->assertJsonPath('data.record.in_range', true);

        $this->getJson('/api/v1/pharmacy/temperatures?out_of_range=1')->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_temperature_excursion_cannot_quarantine_a_foreign_batch(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('admin'));

        // A batch belonging to a grocery product.
        $foreignProduct = $this->medicine(['business_type' => 'grocery']);
        $foreignBatch = $this->batch($foreignProduct, ['quantity' => 10]);

        // The medical user must not be able to quarantine it by guessing the ID.
        $this->postJson('/api/v1/pharmacy/temperatures', [
            'temperature' => 20,
            'min_allowed' => 2,
            'max_allowed' => 8,
            'product_batch_id' => $foreignBatch->id,
        ])->assertStatus(422);

        $this->assertNull($foreignBatch->fresh()->quarantined_at);
    }

    public function test_medicine_return_and_claim_reject_a_foreign_patient(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('admin'));
        $product = $this->medicine(['stock_quantity' => 10]);
        $provider = $this->postJson('/api/v1/pharmacy/insurance-providers', [
            'name' => 'NH', 'code' => 'NH',
        ])->assertStatus(201)->json('data');
        $foreignPatient = Patient::create(['name' => 'Foreign', 'business_type' => 'grocery']);

        $this->postJson('/api/v1/pharmacy/medicine-returns', [
            'patient_id' => $foreignPatient->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertStatus(422);

        $this->postJson('/api/v1/pharmacy/insurance-claims', [
            'insurance_provider_id' => $provider['id'],
            'patient_id' => $foreignPatient->id,
        ])->assertStatus(422);
    }

    public function test_stock_recall_notice_recalls_all_listed_batches(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('admin'));
        $product = $this->medicine();
        $b1 = $this->batch($product, ['quantity' => 10]);
        $b2 = $this->batch($product, ['quantity' => 10]);

        $recall = $this->postJson('/api/v1/pharmacy/recalls', [
            'title' => 'Manufacturer batch recall',
            'reason' => 'Contamination',
            'source' => 'DRAP',
            'batch_ids' => [$b1->id, $b2->id],
        ])->assertStatus(201)->json('data');

        $this->assertSame('open', $recall['status']);
        $this->assertSame(0, (int) $product->refresh()->stock_quantity);
        $this->assertNotNull($b1->fresh()->recalled_at);
        $this->assertNotNull($b2->fresh()->recalled_at);
        $this->assertSame($recall['id'], $b1->fresh()->recall_notice_id);

        $this->patchJson("/api/v1/pharmacy/recalls/{$recall['id']}/resolve")
            ->assertOk()->assertJsonPath('data.status', 'resolved');
    }

    public function test_batch_traceability_lists_movements(): void
    {
        $this->medical();
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $product = $this->medicine();
        $batch = $this->batch($product, ['quantity' => 10]);

        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        Sanctum::actingAs($admin);
        $trace = $this->getJson("/api/v1/pharmacy/batches/{$batch->id}/trace")
            ->assertOk()->json('data');

        $this->assertSame($batch->id, $trace['batch']['id']);
        $this->assertTrue(collect($trace['movements'])->contains('type', 'sale'));
    }

    // ------------------------------------------------------------------
    // Prescriptions: attachments, refills, dosage records
    // ------------------------------------------------------------------

    public function test_prescription_dosage_records_refill_and_attachment(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('admin'));
        $drug = $this->medicine();

        $rx = $this->postJson('/api/v1/prescriptions', [
            'patient_name' => 'Ali',
            'items' => [['product_id' => $drug->id, 'quantity' => 2]],
            'refills_authorized' => 2,
            'is_repeat_allowed' => true,
            'valid_until' => now()->addMonth()->toDateString(),
            'dosage_records' => [[
                'product_id' => $drug->id,
                'dosage' => '500mg',
                'frequency' => 'twice daily',
                'duration' => '5 days',
            ]],
        ])->assertStatus(201)->json('data');

        $this->assertSame(2, $rx['refills_authorized']);
        $this->assertSame(2, $rx['remaining_refills']);
        $this->assertTrue($rx['is_repeat_allowed']);
        $this->assertCount(1, $rx['dosage_records']);
        $this->assertSame('500mg', $rx['dosage_records'][0]['dosage']);

        // Replace dosage records.
        $this->putJson("/api/v1/prescriptions/{$rx['id']}/dosage-records", [
            'dosage_records' => [[
                'product_id' => $drug->id, 'dosage' => '250mg', 'frequency' => 'once daily',
            ]],
        ])->assertOk()->assertJsonPath('data.dosage_records.0.dosage', '250mg');

        // Authorise a repeat refill.
        $this->postJson("/api/v1/prescriptions/{$rx['id']}/refill", ['refills_authorized' => 3])
            ->assertOk()->assertJsonPath('data.refills_authorized', 3);
    }

    // ------------------------------------------------------------------
    // Supplier verification
    // ------------------------------------------------------------------

    public function test_supplier_verification_records_licence_state(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('admin'));

        $supplier = $this->postJson('/api/v1/suppliers', [
            'name' => 'Pharma Distributors',
            'license_number' => 'DL-1234',
            'license_expiry' => now()->addYear()->toDateString(),
        ])->assertStatus(201)->json('data');

        $this->assertSame('unverified', $supplier['verification_status']);

        $verified = $this->patchJson("/api/v1/suppliers/{$supplier['id']}/verify", [
            'verification_status' => 'verified',
        ])->assertOk()->json('data');

        $this->assertSame('verified', $verified['verification_status']);
        $this->assertNotNull($verified['verified_at']);
        $this->assertTrue(Supplier::find($supplier['id'])->isVerified());

        // A licence that has already expired does not count as verified.
        Supplier::find($supplier['id'])->update(['license_expiry' => now()->subDay()->toDateString()]);
        $this->assertFalse(Supplier::find($supplier['id'])->isVerified());
    }

    public function test_supplier_verify_cannot_touch_a_foreign_business_supplier(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('admin'));

        $foreign = Supplier::create([
            'name' => 'Grocery Supplier',
            'business_type' => 'grocery',
            'verification_status' => 'unverified',
        ]);

        $this->patchJson("/api/v1/suppliers/{$foreign->id}/verify", [
            'verification_status' => 'verified',
        ])->assertStatus(403);

        $this->assertSame('unverified', $foreign->fresh()->verification_status);
    }

    // ------------------------------------------------------------------
    // Medicine returns
    // ------------------------------------------------------------------

    public function test_medicine_return_restocks_a_sellable_batch_and_writes_off_an_expired_one(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('admin'));
        $product = $this->medicine();
        $good = $this->batch($product, ['quantity' => 10]);
        $expired = $this->batch($product, [
            'quantity' => 5,
            'expiry_date' => now()->subDay()->toDateString(),
        ]);

        // Return 3 units to the good lot -> restocked.
        $ret = $this->postJson('/api/v1/pharmacy/medicine-returns', [
            'reason' => 'Patient changed medicine',
            'items' => [[
                'product_id' => $product->id,
                'product_batch_id' => $good->id,
                'quantity' => 3,
                'unit_price' => 100,
            ]],
        ])->assertStatus(201)->json('data');

        $this->assertTrue((bool) $ret['items'][0]['restocked']);
        $this->assertSame(13, (int) $good->fresh()->quantity);
        // Product aggregate = both seeded lots (10 + 5) + the 3 restocked units.
        $this->assertSame(18, (int) $product->refresh()->stock_quantity);

        // Return to an expired lot -> write-off (never re-enters sellable stock).
        $ret2 = $this->postJson('/api/v1/pharmacy/medicine-returns', [
            'items' => [[
                'product_id' => $product->id,
                'product_batch_id' => $expired->id,
                'quantity' => 2,
                'unit_price' => 100,
            ]],
        ])->assertStatus(201)->json('data');

        $this->assertFalse((bool) $ret2['items'][0]['restocked']);
        $this->assertSame(5, (int) $expired->fresh()->quantity);
    }

    // ------------------------------------------------------------------
    // Insurance
    // ------------------------------------------------------------------

    public function test_insurance_provider_and_claim_workflow(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('admin'));
        $product = $this->medicine(['stock_quantity' => 20]);

        $provider = $this->postJson('/api/v1/pharmacy/insurance-providers', [
            'name' => 'National Health',
            'code' => 'NH',
            'coverage_percent' => 80,
        ])->assertStatus(201)->json('data');

        $order = $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_method' => 'cash',
        ])->assertStatus(201)->json('data');

        $claim = $this->postJson('/api/v1/pharmacy/insurance-claims', [
            'insurance_provider_id' => $provider['id'],
            'pos_order_id' => $order['id'],
            'policy_number' => 'POL-1',
            'member_name' => 'Ali',
        ])->assertStatus(201)->json('data');

        $this->assertSame('pending', $claim['status']);
        // The order total includes tax, so the copay is 20% of the order total.
        $expectedCopay = round((float) $order['total'] * 0.2, 2);
        $this->assertEqualsWithDelta($expectedCopay, (float) $claim['patient_copay'], 0.01);

        $this->putJson("/api/v1/pharmacy/insurance-claims/{$claim['id']}", [
            'status' => 'approved',
            'approved_amount' => 160,
        ])->assertOk()->assertJsonPath('data.status', 'approved');

        // A provider with claims cannot be deleted.
        $this->deleteJson("/api/v1/pharmacy/insurance-providers/{$provider['id']}")
            ->assertStatus(409);
    }

    // ------------------------------------------------------------------
    // Pharmacy POS
    // ------------------------------------------------------------------

    public function test_medicine_search_matches_generic_name_and_returns_sellable_batches(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('cashier'));
        $product = $this->medicine(['name' => 'Panadol Extra', 'generic_name' => 'Paracetamol']);
        $this->batch($product, ['quantity' => 10, 'batch_number' => 'OK-LOT']);
        $this->batch($product, [
            'quantity' => 5,
            'batch_number' => 'EXPIRED-LOT',
            'expiry_date' => now()->subDay()->toDateString(),
        ]);

        $res = $this->getJson('/api/v1/pharmacy/search?q=Paracetamol')->assertOk()->json('data');
        $this->assertCount(1, $res);
        $this->assertSame('Panadol Extra', $res[0]['name']);
        $this->assertSame('Paracetamol', $res[0]['generic_name']);
        // Only the non-expired lot is in the sellable pool.
        $this->assertSame(1, count($res[0]['batches']));
        $this->assertSame('OK-LOT', $res[0]['batches'][0]['batch_number']);
    }

    public function test_dispense_check_warns_on_interaction_without_blocking(): void
    {
        $this->medical();
        $admin = $this->user('admin');
        Sanctum::actingAs($admin);
        $a = $this->medicine(['name' => 'Warfarin 5mg', 'generic_name' => 'Warfarin']);
        $b = $this->medicine(['name' => 'Aspirin 100mg', 'generic_name' => 'Aspirin']);

        $this->postJson('/api/v1/pharmacy/interactions', [
            'ingredient_a' => 'Warfarin',
            'ingredient_b' => 'Aspirin',
            'severity' => 'major',
            'description' => 'Bleeding risk',
        ])->assertStatus(201);

        Sanctum::actingAs($this->user('cashier'));
        $res = $this->postJson('/api/v1/pharmacy/dispense-check', [
            'items' => [['product_id' => $a->id], ['product_id' => $b->id]],
        ])->assertOk()->json('data');

        $this->assertTrue($res['can_dispense']);
        $this->assertCount(1, $res['interaction_warnings']);
        $this->assertSame('major', $res['interaction_warnings'][0]['severity']);
    }

    // ------------------------------------------------------------------
    // Safety gate on the sale flow
    // ------------------------------------------------------------------

    public function test_unverified_prescription_is_refused_for_a_prescription_medicine(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('cashier'));
        $drug = $this->medicine(['prescription_required' => true, 'stock_quantity' => 20]);
        $rx = Prescription::create([
            'patient_name' => 'Patient',
            'status' => 'awaiting',
            'verification_status' => 'unverified',
            'items' => [['product_id' => $drug->id, 'quantity' => 1]],
            'business_type' => 'medical',
        ]);

        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $drug->id, 'quantity' => 1]],
            'payment_method' => 'cash',
            'prescription_id' => $rx->id,
        ])->assertStatus(422);

        // Verify the prescription -> the sale succeeds.
        Sanctum::actingAs($this->user('admin'));
        $this->patchJson("/api/v1/prescriptions/{$rx->id}/verify", ['verification_status' => 'verified'])
            ->assertOk();

        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $drug->id, 'quantity' => 1]],
            'payment_method' => 'cash',
            'prescription_id' => $rx->id,
        ])->assertStatus(201);
    }

    public function test_pharmacist_requirement_blocks_a_non_pharmacist_sale(): void
    {
        $this->medical();
        Setting::set('pharmacy_require_pharmacist', '1');
        Setting::flushMemo();

        $drug = $this->medicine(['stock_quantity' => 20]);
        $cashier = $this->user('cashier');

        // A plain cashier is not a pharmacist.
        Sanctum::actingAs($cashier);
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $drug->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(422);

        // A named authorising pharmacist from another business type is refused.
        $foreignPharmacist = $this->user('admin', ['business_type' => 'grocery']);
        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $drug->id, 'quantity' => 1]],
            'payment_method' => 'cash',
            'pharmacist_id' => $foreignPharmacist->id,
        ])->assertStatus(422);

        // Marking the cashier as a pharmacist unblocks the sale.
        $cashier->update(['is_pharmacist' => true]);
        Sanctum::actingAs($cashier->fresh());
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $drug->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(201);
    }

    public function test_expired_sales_can_be_allowed_by_the_configured_pharmacy_rule(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('cashier'));
        $drug = $this->medicine(['expiry_date' => now()->subDay()->toDateString(), 'stock_quantity' => 20]);

        // Default strict rule blocks the expired medicine.
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $drug->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(422);

        // An admin can relax the rule explicitly.
        Setting::set('pharmacy_block_expired_sales', '0');
        Setting::flushMemo();
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $drug->id, 'quantity' => 1]],
            'payment_method' => 'cash',
        ])->assertStatus(201);
    }

    public function test_controlled_drug_sale_requires_prescription_and_writes_register(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('admin'));
        $drug = $this->medicine(['is_controlled' => true, 'prescription_required' => true, 'stock_quantity' => 20]);

        $rx = Prescription::create([
            'patient_name' => 'Patient',
            'status' => 'awaiting',
            'verification_status' => 'verified',
            'items' => [['product_id' => $drug->id, 'quantity' => 1]],
            'business_type' => 'medical',
        ]);

        // Missing patient / doctor identity is refused.
        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $drug->id, 'quantity' => 1]],
            'payment_method' => 'cash',
            'prescription_id' => $rx->id,
        ])->assertStatus(422);

        // Complete identity succeeds and writes the register.
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $drug->id, 'quantity' => 1]],
            'payment_method' => 'cash',
            'prescription_id' => $rx->id,
            'patient_name' => 'Ali',
            'doctor_name' => 'Dr. F',
        ])->assertStatus(201);

        $this->assertDatabaseHas('controlled_drug_entries', [
            'product_id' => $drug->id,
            'patient_name' => 'Ali',
            'doctor_name' => 'Dr. F',
        ]);
    }

    // ------------------------------------------------------------------
    // Reports
    // ------------------------------------------------------------------

    public function test_pharmacy_reports_return_real_scoped_data(): void
    {
        $this->medical();
        Sanctum::actingAs($this->user('admin'));
        $drug = $this->medicine(['name' => 'Report Med']);
        $this->batch($drug, ['quantity' => 20, 'cost_price' => 50, 'expiry_date' => now()->addDays(10)->toDateString()]);

        Sanctum::actingAs($this->user('cashier'));
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $drug->id, 'quantity' => 4]],
            'payment_method' => 'cash',
        ])->assertStatus(201);

        Sanctum::actingAs($this->user('admin'));

        $sales = $this->getJson('/api/v1/pharmacy/reports/medicine-sales')->assertOk()->json('data');
        $this->assertEquals(400, $sales['totals']['revenue']);

        $batchInv = $this->getJson('/api/v1/pharmacy/reports/batch-inventory')->assertOk()->json('data');
        $this->assertGreaterThan(0, $batchInv['totals']['units']);

        $expiry = $this->getJson('/api/v1/pharmacy/reports/expiry')->assertOk()->json('data');
        $this->assertCount(1, $expiry['near_expiry']);

        $profit = $this->getJson('/api/v1/pharmacy/reports/profitability')->assertOk()->json('data');
        $this->assertEquals(200, $profit['totals']['gross_profit']);

        $valuation = $this->getJson('/api/v1/pharmacy/reports/valuation')->assertOk()->json('data');
        $this->assertGreaterThan(0, $valuation['totals']['retail_value']);

        // A non-medical vertical cannot reach the reports.
        Setting::set('business_type', 'retail');
        Setting::flushMemo();
        $this->getJson('/api/v1/pharmacy/reports/medicine-sales')->assertStatus(403);
    }
}
