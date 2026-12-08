<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Catering delivery & logistics per event.
     *
     * Captures the vehicle, driver and the setup time so the event crew knows
     * when and where to set up, plus when delivery was completed.
     *
     *   catering_deliveries
     *     id, catering_event_id, vehicle, driver_name, driver_phone,
     *     setup_time, delivered_at, notes, timestamps
     *
     * Additive.
     */
    public function up(): void
    {
        Schema::create('catering_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_event_id')->constrained('catering_events')->cascadeOnDelete();
            $table->string('vehicle', 80)->nullable();
            $table->string('driver_name', 120)->nullable();
            $table->string('driver_phone', 40)->nullable();
            $table->timestamp('setup_time')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->index(['catering_event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catering_deliveries');
    }
};
