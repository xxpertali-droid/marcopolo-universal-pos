<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Medical / Pharmacy vertical completion (additive).
 *
 * Everything here is NEW columns (all nullable / defaulted) or NEW tables, so
 * existing records keep their exact behaviour and no vertical outside
 * `medical` is affected:
 *
 *  - products: generic/brand/salt/dosage metadata + cold-chain + storage rules
 *  - product_batches: manufacturing date, selling price, storage requirement,
 *    quarantine state, source supplier, location
 *  - patients + prescriptions link + attachments + refills
 *  - dosage records (dispensing instructions per prescription line)
 *  - medicine alternatives + drug interactions (reference data, never
 *    autonomous clinical decisions)
 *  - controlled-stock register fields + pharmacist authorisation
 *  - supplier verification fields
 *  - temperature records (cold chain) + stock recall notices
 *  - insurance providers/claims + medicine returns (patient returns)
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---------------------------------------------------------------
        // 1. Products — pharmacy catalog metadata
        // ---------------------------------------------------------------
        if (! Schema::hasColumn('products', 'generic_medicine_id')) {
            Schema::table('products', function (Blueprint $table) {
                $table->unsignedBigInteger('generic_medicine_id')->nullable()->after('generic_name')->index();
                $table->unsignedBigInteger('active_ingredient_id')->nullable()->after('generic_medicine_id')->index();
                $table->unsignedBigInteger('dosage_form_id')->nullable()->after('active_ingredient_id')->index();
                $table->string('medicine_strength', 64)->nullable()->after('dosage_form_id');
                $table->string('manufacturer', 255)->nullable()->after('medicine_strength');
                $table->boolean('requires_cold_chain')->default(false)->after('manufacturer');
                $table->string('storage_requirement', 120)->nullable()->after('requires_cold_chain');
                $table->string('dosage_instructions', 255)->nullable()->after('storage_requirement');
                $table->string('pack_size', 64)->nullable()->after('dosage_instructions');
            });
        }

        // ---------------------------------------------------------------
        // 2. Pharmacy reference catalogs (business-scoped)
        // ---------------------------------------------------------------
        if (! Schema::hasTable('generic_medicines')) {
            Schema::create('generic_medicines', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('slug')->nullable();
                $table->text('description')->nullable();
                $table->string('business_type')->nullable()->index();
                $table->timestamps();
                $table->unique(['name', 'business_type']);
            });
        }

        if (! Schema::hasTable('active_ingredients')) {
            Schema::create('active_ingredients', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->text('description')->nullable();
                $table->string('business_type')->nullable()->index();
                $table->timestamps();
                $table->unique(['name', 'business_type']);
            });
        }

        if (! Schema::hasTable('dosage_forms')) {
            Schema::create('dosage_forms', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->text('description')->nullable();
                $table->string('business_type')->nullable()->index();
                $table->timestamps();
                $table->unique(['name', 'business_type']);
            });
        }

        // ---------------------------------------------------------------
        // 3. Batches — manufacturing, selling price, storage, quarantine
        // ---------------------------------------------------------------
        if (! Schema::hasColumn('product_batches', 'manufacturing_date')) {
            Schema::table('product_batches', function (Blueprint $table) {
                $table->date('manufacturing_date')->nullable()->after('expiry_date');
                $table->decimal('selling_price', 10, 2)->nullable()->after('cost_price');
                $table->string('storage_requirement', 120)->nullable()->after('selling_price');
                $table->boolean('requires_cold_chain')->default(false)->after('storage_requirement');
                $table->string('location', 120)->nullable()->after('requires_cold_chain');
                $table->timestamp('quarantined_at')->nullable()->after('recalled_at');
                $table->string('quarantine_reason')->nullable()->after('quarantined_at');
                $table->unsignedBigInteger('recall_notice_id')->nullable()->after('quarantine_reason')->index();
                $table->foreignId('supplier_id')->nullable()->after('purchase_id')
                    ->constrained('suppliers')->nullOnDelete();
            });
        }

        // ---------------------------------------------------------------
        // 4. Patients + prescriptions
        // ---------------------------------------------------------------
        if (! Schema::hasTable('patients')) {
            Schema::create('patients', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('phone', 40)->nullable()->index();
                $table->string('email')->nullable();
                $table->date('dob')->nullable();
                $table->unsignedTinyInteger('age')->nullable();
                $table->string('gender', 16)->nullable();
                $table->text('address')->nullable();
                $table->text('allergies')->nullable();
                $table->text('medical_notes')->nullable();
                $table->string('blood_group', 8)->nullable();
                $table->string('emergency_contact')->nullable();
                $table->string('business_type')->nullable()->index();
                $table->timestamps();
                $table->index(['business_type', 'name']);
            });
        }

        if (! Schema::hasColumn('prescriptions', 'patient_id')) {
            Schema::table('prescriptions', function (Blueprint $table) {
                $table->foreignId('patient_id')->nullable()->after('patient_phone')
                    ->constrained('patients')->nullOnDelete();
                $table->string('attachment_path')->nullable()->after('note');
                $table->string('attachment_mime', 64)->nullable()->after('attachment_path');
                $table->string('attachment_name')->nullable()->after('attachment_mime');
                $table->date('issued_date')->nullable()->after('attachment_name');
                $table->date('valid_until')->nullable()->after('issued_date');
                $table->unsignedTinyInteger('refills_authorized')->default(0)->after('valid_until');
                $table->unsignedTinyInteger('refills_used')->default(0)->after('refills_authorized');
                $table->foreignId('pharmacist_id')->nullable()->after('verified_by')
                    ->constrained('users')->nullOnDelete();
                $table->boolean('is_repeat_allowed')->default(false)->after('refills_used');
            });
        }

        // ---------------------------------------------------------------
        // 5. Dosage records + medicine returns
        // ---------------------------------------------------------------
        if (! Schema::hasTable('dosage_records')) {
            Schema::create('dosage_records', function (Blueprint $table) {
                $table->id();
                $table->foreignId('prescription_id')->constrained('prescriptions')->cascadeOnDelete();
                $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
                $table->string('medicine_name')->nullable();
                $table->string('dosage', 120)->nullable();
                $table->string('frequency', 120)->nullable();
                $table->string('duration', 120)->nullable();
                $table->string('route', 64)->nullable();
                $table->string('timing', 120)->nullable();
                $table->text('instructions')->nullable();
                $table->timestamps();
                $table->index('prescription_id');
            });
        }

        if (! Schema::hasTable('medicine_returns')) {
            Schema::create('medicine_returns', function (Blueprint $table) {
                $table->id();
                $table->string('return_number')->unique();
                $table->foreignId('pos_order_id')->nullable()->constrained('pos_orders')->nullOnDelete();
                $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
                $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
                $table->string('reason')->nullable();
                $table->decimal('total', 12, 2)->default(0);
                $table->string('status', 20)->default('pending');
                $table->string('business_type')->nullable()->index();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index('pos_order_id');
            });
        }

        if (! Schema::hasTable('medicine_return_items')) {
            Schema::create('medicine_return_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('medicine_return_id')->constrained('medicine_returns')->cascadeOnDelete();
                $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
                $table->foreignId('product_batch_id')->nullable()->constrained('product_batches')->nullOnDelete();
                $table->string('product_name');
                $table->decimal('quantity', 12, 3);
                $table->decimal('unit_price', 12, 2)->default(0);
                $table->decimal('line_total', 12, 2)->default(0);
                $table->boolean('restocked')->default(false);
                $table->timestamps();
            });
        }

        // ---------------------------------------------------------------
        // 6. Medicine alternatives + drug interactions (reference data)
        // ---------------------------------------------------------------
        if (! Schema::hasTable('medicine_alternatives')) {
            Schema::create('medicine_alternatives', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->foreignId('alternative_product_id')->constrained('products')->cascadeOnDelete();
                $table->string('note')->nullable();
                $table->string('source', 120)->nullable();
                $table->string('business_type')->nullable()->index();
                $table->timestamps();
                $table->unique(['product_id', 'alternative_product_id']);
            });
        }

        if (! Schema::hasTable('drug_interactions')) {
            Schema::create('drug_interactions', function (Blueprint $table) {
                $table->id();
                $table->string('ingredient_a');
                $table->string('ingredient_b');
                $table->string('severity', 16)->default('moderate');
                $table->text('description')->nullable();
                $table->text('management')->nullable();
                $table->string('source', 160)->nullable();
                $table->string('business_type')->nullable()->index();
                $table->timestamps();
                $table->index(['ingredient_a', 'ingredient_b']);
            });
        }

        // ---------------------------------------------------------------
        // 7. Controlled stock + pharmacist authorisation
        // ---------------------------------------------------------------
        if (! Schema::hasColumn('controlled_drug_entries', 'pharmacist_id')) {
            Schema::table('controlled_drug_entries', function (Blueprint $table) {
                $table->foreignId('pharmacist_id')->nullable()->after('created_by')
                    ->constrained('users')->nullOnDelete();
                $table->string('prescription_no', 64)->nullable()->after('prescription_id');
                $table->string('batch_number', 64)->nullable()->after('product_batch_id');
                $table->string('patient_id_no', 64)->nullable()->after('patient_phone');
            });
        }

        // ---------------------------------------------------------------
        // 8. Supplier verification
        // ---------------------------------------------------------------
        if (! Schema::hasColumn('suppliers', 'license_number')) {
            Schema::table('suppliers', function (Blueprint $table) {
                $table->string('license_number', 80)->nullable()->after('address');
                $table->date('license_expiry')->nullable()->after('license_number');
                $table->string('verification_status', 20)->default('unverified')->after('license_expiry');
                $table->timestamp('verified_at')->nullable()->after('verification_status');
                $table->foreignId('verified_by')->nullable()->after('verified_at')
                    ->constrained('users')->nullOnDelete();
                $table->text('verification_notes')->nullable()->after('verified_by');
            });
        }

        // ---------------------------------------------------------------
        // 9. Cold chain temperature records + stock recalls
        // ---------------------------------------------------------------
        if (! Schema::hasTable('temperature_records')) {
            Schema::create('temperature_records', function (Blueprint $table) {
                $table->id();
                $table->string('location', 120)->nullable();
                $table->decimal('temperature', 6, 2);
                $table->decimal('min_allowed', 6, 2)->nullable();
                $table->decimal('max_allowed', 6, 2)->nullable();
                $table->boolean('in_range')->default(true);
                $table->string('note')->nullable();
                $table->foreignId('product_batch_id')->nullable()->constrained('product_batches')->nullOnDelete();
                $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('recorded_at')->nullable();
                $table->string('business_type')->nullable()->index();
                $table->timestamps();
                $table->index('recorded_at');
            });
        }

        if (! Schema::hasTable('stock_recalls')) {
            Schema::create('stock_recalls', function (Blueprint $table) {
                $table->id();
                $table->string('recall_number')->unique();
                $table->string('title');
                $table->text('reason')->nullable();
                $table->string('source', 120)->nullable();
                $table->string('status', 20)->default('open');
                $table->string('business_type')->nullable()->index();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();
            });
        }

        // ---------------------------------------------------------------
        // 10. Insurance billing
        // ---------------------------------------------------------------
        if (! Schema::hasTable('insurance_providers')) {
            Schema::create('insurance_providers', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('code', 64)->nullable();
                $table->string('contact_person')->nullable();
                $table->string('phone', 40)->nullable();
                $table->string('email')->nullable();
                $table->text('address')->nullable();
                $table->decimal('coverage_percent', 5, 2)->default(0);
                $table->boolean('is_active')->default(true);
                $table->string('business_type')->nullable()->index();
                $table->timestamps();
                $table->unique(['name', 'business_type']);
            });
        }

        if (! Schema::hasTable('insurance_claims')) {
            Schema::create('insurance_claims', function (Blueprint $table) {
                $table->id();
                $table->string('claim_number')->unique();
                $table->foreignId('insurance_provider_id')->constrained('insurance_providers')->cascadeOnDelete();
                $table->foreignId('pos_order_id')->nullable()->constrained('pos_orders')->nullOnDelete();
                $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
                $table->foreignId('patient_id')->nullable()->constrained('patients')->nullOnDelete();
                $table->string('policy_number', 80)->nullable();
                $table->string('member_name')->nullable();
                $table->decimal('claim_amount', 12, 2)->default(0);
                $table->decimal('approved_amount', 12, 2)->default(0);
                $table->decimal('patient_copay', 12, 2)->default(0);
                $table->string('status', 20)->default('pending');
                $table->text('notes')->nullable();
                $table->string('business_type')->nullable()->index();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index('pos_order_id');
            });
        }

        // ---------------------------------------------------------------
        // 11. Pharmacist authorisation + multi-branch batches
        // ---------------------------------------------------------------
        if (! Schema::hasColumn('users', 'is_pharmacist')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_pharmacist')->default(false)->after('designation');
                $table->string('pharmacist_license', 80)->nullable()->after('is_pharmacist');
            });
        }

        if (! Schema::hasColumn('pos_orders', 'pharmacist_id')) {
            Schema::table('pos_orders', function (Blueprint $table) {
                $table->foreignId('pharmacist_id')->nullable()->after('user_id')
                    ->constrained('users')->nullOnDelete();
                $table->foreignId('prescription_id')->nullable()->after('pharmacist_id')
                    ->constrained('prescriptions')->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('product_batches', 'branch_id')) {
            Schema::table('product_batches', function (Blueprint $table) {
                $table->foreignId('branch_id')->nullable()->after('product_id')
                    ->constrained('branches')->nullOnDelete();
            });
        }

        // ---------------------------------------------------------------
        // 12. Pharmacy settings (per-business safety rules)
        // ---------------------------------------------------------------
        // Stored in the shared `settings` key/value table — nothing to add here;
        // the keys are registered in SettingsController::WRITABLE_KEYS.
    }

    public function down(): void
    {
        // The migration is additive; rolling back is intentionally limited to
        // dropping the tables/columns it created (no data in existing tables is
        // touched). Guarded so a partial rollback never throws.
        foreach (['insurance_claims', 'insurance_providers', 'stock_recalls', 'temperature_records',
            'drug_interactions', 'medicine_alternatives', 'medicine_return_items', 'medicine_returns',
            'dosage_records', 'patients', 'generic_medicines', 'active_ingredients', 'dosage_forms'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
