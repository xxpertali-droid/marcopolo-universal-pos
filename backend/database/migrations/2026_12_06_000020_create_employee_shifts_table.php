<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Employee shift scheduling (planned shifts alongside daily attendance).
     *
     * A shift is a planned work period for a staff member on a given date:
     *  - start/end times (with an optional break)
     *  - an optional assigned register (so cashier shifts map to a drawer)
     *  - status: scheduled → completed, or cancelled
     *
     * This is scheduling data only — actual attendance is tracked separately in
     * `attendance_records` (check-in/out). Additive; existing rows untouched.
     */
    public function up(): void
    {
        Schema::create('employee_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('shift_date');
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedSmallInteger('break_minutes')->default(0);
            $table->foreignId('register_id')->nullable()->constrained('registers')->nullOnDelete();
            $table->string('notes')->nullable();
            $table->enum('status', ['scheduled', 'completed', 'cancelled'])->default('scheduled');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'shift_date']);
            $table->index('shift_date');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_shifts');
    }
};
