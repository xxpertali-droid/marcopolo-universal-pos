<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Employee management: staff profile fields + daily attendance.
     *
     *  - `users` gain employee attributes (code, designation, hire date, base
     *    salary, commission rate). Nullable/additive — auth is untouched.
     *  - `attendance_records` — one row per staff member per day.
     *
     * All additive; existing users and their auth fields are preserved.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('employee_code')->nullable()->unique()->after('phone');
            $table->string('designation')->nullable()->after('employee_code');
            $table->date('hire_date')->nullable()->after('designation');
            $table->decimal('base_salary', 12, 2)->nullable()->after('hire_date');
            $table->decimal('commission_rate', 5, 2)->default(0)->after('base_salary');
        });

        Schema::create('attendance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->timestamp('check_in')->nullable();
            $table->timestamp('check_out')->nullable();
            $table->enum('status', ['present', 'absent', 'leave', 'half_day'])->default('present');
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'date']);
            $table->index('date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_records');

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['employee_code']);
            $table->dropColumn(['employee_code', 'designation', 'hire_date', 'base_salary', 'commission_rate']);
        });
    }
};
