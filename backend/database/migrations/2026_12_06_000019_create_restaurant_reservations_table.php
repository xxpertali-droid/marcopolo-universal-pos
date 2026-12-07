<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Restaurant table reservations (the "reserved" half of the floor plan).
     *
     * A reservation holds a table for a guest at a future date/time. It is a
     * booking record, distinct from the table's live `status` (available /
     * occupied / reserved / cleaning). Statuses:
     *  - reserved   — booked, awaiting arrival
     *  - seated     — guest arrived and was seated (table becomes occupied)
     *  - completed  — the booking is done (walked out / bill closed)
     *  - cancelled  — the booking was called off / no-show
     *
     * All additive. Existing `restaurant_tables` rows are untouched.
     */
    public function up(): void
    {
        Schema::create('restaurant_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_table_id')->constrained('restaurant_tables')->restrictOnDelete();
            $table->string('guest_name');
            $table->string('guest_phone')->nullable();
            $table->integer('guests_count')->default(1);
            $table->dateTime('reserved_at');               // when the party is expected
            $table->text('notes')->nullable();
            $table->enum('status', ['reserved', 'seated', 'completed', 'cancelled'])->default('reserved');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status');
            $table->index('reserved_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_reservations');
    }
};
