<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Link a prescription to the sale that dispensed it (pharmacy).
     *
     * A prescription now carries the patient's age, an optional dispensing note
     * and — once the medicines are rung up — the POS order that fulfilled it.
     * This makes the prescription searchable by patient/doctor and ties the
     * dispensed quantities to the actual sale for audit.
     *
     *   pos_order_id   the sale that dispensed this prescription (nullable until sold)
     *   patient_age    patient age in years (required for controlled drugs)
     *   note           dispensing / clinical note (e.g. dosage instructions)
     *
     * All additive.
     */
    public function up(): void
    {
        Schema::table('prescriptions', function (Blueprint $table) {
            $table->foreignId('pos_order_id')->nullable()->after('user_id')->constrained('pos_orders')->nullOnDelete();
            $table->unsignedTinyInteger('patient_age')->nullable()->after('patient_phone');
            $table->text('note')->nullable()->after('doctor_name');
            $table->index('doctor_name');
            $table->index('patient_name');
        });
    }

    public function down(): void
    {
        Schema::table('prescriptions', function (Blueprint $table) {
            $table->dropIndex(['doctor_name']);
            $table->dropIndex(['patient_name']);
            $table->dropConstrainedForeignId('pos_order_id');
            $table->dropColumn(['patient_age', 'note']);
        });
    }
};
