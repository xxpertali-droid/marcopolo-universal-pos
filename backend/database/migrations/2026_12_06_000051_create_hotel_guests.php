<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hotel guest profiles.
     *
     * A guest carries identity (CNIC / national ID / passport) and an optional
     * ID image. Reservations link to a guest so the stay history is queryable.
     * Additive; existing reservations keep their inline guest_name/phone.
     */
    public function up(): void
    {
        Schema::create('hotel_guests', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('phone', 40)->nullable();
            $table->string('email')->nullable();
            $table->string('id_type', 20)->nullable(); // cnic | passport | national_id
            $table->string('id_number', 40)->nullable();
            $table->string('id_image')->nullable();
            $table->string('address')->nullable();
            $table->text('notes')->nullable();
            $table->string('business_type')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['id_type', 'id_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotel_guests');
    }
};
