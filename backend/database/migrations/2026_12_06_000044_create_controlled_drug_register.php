<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Controlled / narcotic drug register (pharmacy).
     *
     * One row per controlled-drug line dispensed. A sale of a controlled product
     * MUST carry the patient's identity + the prescribing doctor, which are
     * snapshotted here so the register is a self-contained, printable audit
     * trail even if the customer/prescription record is later edited.
     *
     *   controlled_drug_entries
     *     id, pos_order_id, product_id, product_batch_id, prescription_id,
     *     patient_name, patient_phone, patient_age, doctor_name,
     *     quantity, unit_price, line_total, dispensed_at, created_by
     *
     * Additive. No existing table is altered.
     */
    public function up(): void
    {
        Schema::create('controlled_drug_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_order_id')->constrained('pos_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('product_batch_id')->nullable()->constrained('product_batches')->nullOnDelete();
            $table->foreignId('prescription_id')->nullable()->constrained('prescriptions')->nullOnDelete();
            $table->string('patient_name');
            $table->string('patient_phone', 40)->nullable();
            $table->unsignedTinyInteger('patient_age')->nullable();
            $table->string('doctor_name')->nullable();
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('line_total', 12, 2);
            $table->timestamp('dispensed_at');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('product_id');
            $table->index('dispensed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('controlled_drug_entries');
    }
};
