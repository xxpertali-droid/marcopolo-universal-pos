<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hotel maintenance requests.
     *
     * A distinct workflow from housekeeping: a guest/staff reports a room
     * fault (AC, plumbing, lock, …), which puts the room out of order until it
     * is resolved. Creating a request sets the room to `maintenance` (unless it
     * is occupied by a guest); resolving it frees the room back to available.
     *
     *   hotel_maintenance_requests
     *     id, room_id, title, category, priority, status (open/in_progress/
     *     resolved), reported_by, assigned_to, resolved_at, notes, timestamps
     *
     * Additive. No existing table is altered.
     */
    public function up(): void
    {
        Schema::create('hotel_maintenance_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained('hotel_rooms')->cascadeOnDelete();
            $table->string('title');
            $table->string('category', 60)->default('general'); // ac | plumbing | electrical | lock | other
            $table->enum('priority', ['low', 'normal', 'high', 'critical'])->default('normal');
            $table->enum('status', ['open', 'in_progress', 'resolved'])->default('open');
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['status', 'room_id']);
            $table->index('priority');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotel_maintenance_requests');
    }
};
