<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hotel seasonal / dynamic pricing rules.
     *
     * A rate rule overrides the room's base `rate_per_night` for a date window
     * (seasonal pricing) and, optionally, only for one room or one room type
     * (targeted pricing). Rules are resolved most-specific-first when a
     * reservation is created without an explicit rate.
     *
     *   hotel_rate_rules
     *     id, business_type, room_id (nullable), room_type (nullable),
     *     start_date, end_date, rate, priority, is_active, notes,
     *     created_by, timestamps
     *
     * Additive. No existing table is altered. `business_type` tags the rule so
     * vertical isolation (hotel vs. other businesses) is preserved.
     */
    public function up(): void
    {
        Schema::create('hotel_rate_rules', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->default('hotel')->index();
            $table->foreignId('room_id')->nullable()->constrained('hotel_rooms')->cascadeOnDelete();
            $table->string('room_type', 100)->nullable();
            $table->date('start_date');
            $table->date('end_date');
            $table->decimal('rate', 10, 2);
            $table->unsignedTinyInteger('priority')->default(0); // higher wins
            $table->boolean('is_active')->default(true);
            $table->string('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['start_date', 'end_date', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotel_rate_rules');
    }
};
