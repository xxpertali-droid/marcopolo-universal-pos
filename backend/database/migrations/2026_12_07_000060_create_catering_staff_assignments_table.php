<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Catering staff assignments — cook / waiter / helper per event.
     *
     * Staff are users (the same employees the roster uses). Each assignment
     * carries the charge agreed for that role on that event and a paid flag,
     * so staff-wise charges and pay-outs can be settled per event.
     *
     *   catering_staff_assignments
     *     id, catering_event_id, user_id, staff_role, charge, paid,
     *     notes, timestamps
     *
     * Additive.
     */
    public function up(): void
    {
        Schema::create('catering_staff_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_event_id')->constrained('catering_events')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('staff_role', ['cook', 'waiter', 'helper'])->default('waiter');
            $table->decimal('charge', 10, 2)->default(0);
            $table->decimal('paid', 10, 2)->default(0);
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->index(['catering_event_id', 'staff_role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catering_staff_assignments');
    }
};
