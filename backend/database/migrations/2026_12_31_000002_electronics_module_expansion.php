<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Electronics vertical — module expansion (additive, backward-compatible).
 *
 * Adds the device catalogue (brands → models → specs), dual-IMEI + device
 * lifecycle history, warranty claims, service centres & technicians, repair
 * ticket workflow fields, product bundles, RMA management, used/refurbished
 * device tracking, device activation, supplier warranty and financing fields.
 *
 * Every change is an added table or an added nullable/defaulted column — no
 * existing column is renamed or dropped, so production code keeps working.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---- Device catalogue -------------------------------------------------
        Schema::create('device_models', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brand_id')->nullable()->constrained('brands')->nullOnDelete();
            $table->string('name', 150);
            $table->string('model_number', 80)->nullable();
            $table->string('category', 60)->nullable(); // mobile | tablet | laptop | tv | audio | appliance | accessory
            $table->json('specs')->nullable();          // {ram: "8GB", storage: "128GB", screen: "6.5\"", ...}
            $table->unsignedSmallInteger('release_year')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('brand_id');
            $table->index('category');
            $table->unique(['brand_id', 'name']);
        });

        // ---- Device lifecycle history (append-only) ---------------------------
        Schema::create('device_lifecycle_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('serial_id')->constrained('product_serials')->cascadeOnDelete();
            $table->string('event', 40); // registered, purchased, in_stock, sold, returned, warranty_registered, warranty_claimed, repair_created, repair_delivered, trade_in, buyback, activation, rma, status_changed
            $table->string('description', 500)->nullable();
            $table->json('metadata')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['serial_id', 'created_at']);
            $table->index('event');
        });

        // ---- Warranty claims ---------------------------------------------------
        Schema::create('warranty_claims', function (Blueprint $table) {
            $table->id();
            $table->string('claim_number', 40)->unique();
            $table->foreignId('warranty_id')->nullable()->constrained('warranties')->nullOnDelete();
            $table->foreignId('serial_id')->nullable()->constrained('product_serials')->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name', 150);
            $table->string('customer_phone', 30)->nullable();
            $table->text('issue');
            $table->string('status', 20)->default('open'); // open | approved | rejected | in_repair | resolved | closed
            $table->text('resolution')->nullable();
            $table->date('claim_date');
            $table->timestamp('resolved_at')->nullable();
            $table->string('business_type', 40)->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status');
            $table->index('warranty_id');
        });

        // ---- Service centres & technicians ------------------------------------
        Schema::create('service_centers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('contact_person', 100)->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('address', 300)->nullable();
            $table->boolean('is_authorized')->default(true);
            $table->boolean('is_active')->default(true);
            $table->string('business_type', 40)->nullable()->index();
            $table->timestamps();
        });

        Schema::create('technicians', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('phone', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('specialization', 150)->nullable();
            $table->foreignId('service_center_id')->nullable()->constrained('service_centers')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->string('business_type', 40)->nullable()->index();
            $table->timestamps();
        });

        // ---- Product bundles (electronics kit / accessory bundles) ------------
        Schema::create('product_bundles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('sku', 80)->nullable();
            $table->decimal('price', 12, 2)->default(0);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('business_type', 40)->nullable()->index();
            $table->timestamps();
        });

        Schema::create('product_bundle_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_bundle_id')->constrained('product_bundles')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_price', 12, 2)->nullable();
            $table->timestamps();
        });

        // ---- RMA management ----------------------------------------------------
        Schema::create('rma_requests', function (Blueprint $table) {
            $table->id();
            $table->string('rma_number', 40)->unique();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('serial_id')->nullable()->constrained('product_serials')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name', 150)->nullable();
            $table->string('customer_phone', 30)->nullable();
            $table->text('reason');
            $table->string('claim_type', 20)->default('repair'); // repair | replacement | credit
            $table->string('status', 20)->default('pending');     // pending | sent | replacement_received | credited | rejected | closed
            $table->string('supplier_rma_number', 80)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->string('business_type', 40)->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status');
        });

        // ---- Serial / IMEI / device attributes --------------------------------
        Schema::table('product_serials', function (Blueprint $table) {
            $table->string('imei1', 20)->nullable()->unique()->after('serial_number');
            $table->string('imei2', 20)->nullable()->unique()->after('imei1');
            $table->foreignId('device_model_id')->nullable()->after('product_id')->constrained('device_models')->nullOnDelete();
            $table->foreignId('supplier_id')->nullable()->after('device_model_id')->constrained('suppliers')->nullOnDelete();
            $table->foreignId('purchase_id')->nullable()->after('supplier_id')->constrained('purchases')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->after('purchase_id')->constrained('customers')->nullOnDelete();
            $table->string('condition', 20)->default('new')->after('status'); // new | used | refurbished
            $table->string('grade', 10)->nullable()->after('condition');      // A | B | C
            $table->string('acquisition_type', 20)->default('purchase')->after('grade'); // purchase | trade_in | buyback | transfer
            $table->decimal('cost_price', 12, 2)->nullable()->after('acquisition_type');
            $table->unsignedInteger('supplier_warranty_months')->nullable();
            $table->date('supplier_warranty_end')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->string('activation_code', 40)->nullable();
            $table->string('final_status', 20)->nullable(); // sold | traded_in | scrapped | returned
            $table->text('notes')->nullable();
            // NOTE: product_serials already carries timestamps() from the base
            // migration (2026_11_30_000019); re-adding them here breaks a fresh
            // migrate with "Duplicate column name 'created_at'". Removed.
        });

        // ---- Repair ticket workflow -------------------------------------------
        Schema::table('repair_jobs', function (Blueprint $table) {
            $table->foreignId('service_center_id')->nullable()->after('serial_id')->constrained('service_centers')->nullOnDelete();
            $table->foreignId('technician_id')->nullable()->after('technician')->constrained('technicians')->nullOnDelete();
            $table->text('inspection_notes')->nullable();
            $table->string('approval_status', 20)->default('pending')->after('status'); // pending | approved | rejected
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->unsignedInteger('repair_warranty_days')->nullable();
            $table->date('warranty_end_date')->nullable();
            $table->string('priority', 20)->default('normal');
            $table->decimal('other_charges', 12, 2)->default(0);
        });

        // ---- Trade-in / buyback evaluation ------------------------------------
        Schema::table('trade_ins', function (Blueprint $table) {
            $table->string('device_condition', 20)->nullable(); // new | like_new | good | fair | poor
            $table->text('valuation_notes')->nullable();
            $table->decimal('cost_value', 12, 2)->nullable();
            $table->string('inspected_by', 100)->nullable();
            $table->foreignId('used_serial_id')->nullable()->constrained('product_serials')->nullOnDelete();
            $table->decimal('exchange_adjustment', 12, 2)->nullable();
        });

        // ---- Financing management ---------------------------------------------
        Schema::table('installment_plans', function (Blueprint $table) {
            $table->string('finance_provider', 100)->nullable();
            $table->string('finance_reference', 100)->nullable();
            $table->decimal('processing_fee', 12, 2)->default(0);
            $table->timestamp('approved_at')->nullable();
        });

        // ---- RAM / storage / model variants -----------------------------------
        Schema::table('product_variants', function (Blueprint $table) {
            $table->string('ram', 20)->nullable()->after('color');
            $table->string('storage', 20)->nullable()->after('ram');
            $table->foreignId('device_model_id')->nullable()->after('product_id')->constrained('device_models')->nullOnDelete();
        });

        // ---- Used / refurbished product flag (non-serialised bulk devices) -----
        Schema::table('products', function (Blueprint $table) {
            $table->string('device_condition', 20)->nullable()->after('business_type'); // new | used | refurbished
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('device_condition');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('device_model_id');
            $table->dropColumn(['ram', 'storage']);
        });

        Schema::table('installment_plans', function (Blueprint $table) {
            $table->dropColumn(['finance_provider', 'finance_reference', 'processing_fee', 'approved_at']);
        });

        Schema::table('trade_ins', function (Blueprint $table) {
            $table->dropConstrainedForeignId('used_serial_id');
            $table->dropColumn(['device_condition', 'valuation_notes', 'cost_value', 'inspected_by', 'exchange_adjustment']);
        });

        Schema::table('repair_jobs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('service_center_id');
            $table->dropConstrainedForeignId('technician_id');
            $table->dropColumn([
                'inspection_notes', 'approval_status', 'approved_at', 'received_at',
                'delivered_at', 'repair_warranty_days', 'warranty_end_date', 'priority', 'other_charges',
            ]);
        });

        Schema::table('product_serials', function (Blueprint $table) {
            $table->dropUnique(['imei1']);
            $table->dropUnique(['imei2']);
            $table->dropConstrainedForeignId('device_model_id');
            $table->dropConstrainedForeignId('supplier_id');
            $table->dropConstrainedForeignId('purchase_id');
            $table->dropConstrainedForeignId('customer_id');
            $table->dropColumn([
                'imei1', 'imei2', 'condition', 'grade', 'acquisition_type', 'cost_price',
                'supplier_warranty_months', 'supplier_warranty_end', 'activated_at',
                'activation_code', 'final_status', 'notes',
            ]);
        });

        Schema::dropIfExists('rma_requests');
        Schema::dropIfExists('product_bundle_items');
        Schema::dropIfExists('product_bundles');
        Schema::dropIfExists('technicians');
        Schema::dropIfExists('service_centers');
        Schema::dropIfExists('warranty_claims');
        Schema::dropIfExists('device_lifecycle_events');
        Schema::dropIfExists('device_models');
    }
};
