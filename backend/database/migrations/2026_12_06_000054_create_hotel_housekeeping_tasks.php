<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hotel housekeeping tasks.
     *
     * A task is a cleaning/maintenance job on a room, assigned to a housekeeper
     * and tracked through pending → in_progress → done. The room's status is
     * mirrored by the controller (cleaning → available when done).
     *
     *   hotel_housekeeping_tasks
     *     id, room_id, task_type, assigned_to, priority, status,
     *     notes, completed_at, created_by
     *
     * Additive.
     */
    public function up(): void
    {
        Schema::create('hotel_housekeeping_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained('hotel_rooms')->cascadeOnDelete();
            $table->string('task_type', 40)->default('cleaning');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('priority', ['low', 'normal', 'high'])->default('normal');
            $table->enum('status', ['pending', 'in_progress', 'done'])->default('pending');
            $table->text('notes')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'room_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotel_housekeeping_tasks');
    }
};
