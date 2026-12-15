<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Doctor directory for the Medical / Pharmacy vertical.
     *
     * A doctor is linked to prescriptions (via doctor_id) and carries the
     * professional registration details a pharmacy needs for the controlled /
     * prescription audit trail. The table is business-scoped (additive).
     */
    public function up(): void
    {
        Schema::create('doctors', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('registration_no')->nullable()->index();
            $table->string('specialization')->nullable();
            $table->string('hospital')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->text('address')->nullable();
            $table->string('status')->default('active')->index();
            $table->string('business_type')->nullable()->index();
            $table->timestamps();

            $table->index(['business_type', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctors');
    }
};
