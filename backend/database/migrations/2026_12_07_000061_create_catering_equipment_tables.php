<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Catering equipment master + per-event issue/return records.
     *
     * catering_equipment is the fleet/master (deg, crockery, tents, chairs…)
     * with a total on-hand quantity. catering_equipment_issues tracks what is
     * issued to an event, what came back, and any missing / damaged items —
     * so nothing is silently lost and damage is accountable.
     *
     *   catering_equipment
     *     id, name, type, quantity, unit, notes, is_active, timestamps
     *   catering_equipment_issues
     *     id, catering_event_id, catering_equipment_id, quantity_issued,
     *     quantity_returned, quantity_missing, quantity_damaged,
     *     issued_at, returned_at, status, notes, timestamps
     *
     * Additive.
     */
    public function up(): void
    {
        Schema::create('catering_equipment', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->enum('type', ['deg', 'crockery', 'tents', 'chairs', 'other'])->default('other');
            $table->integer('quantity')->default(0);
            $table->string('unit', 20)->default('pc');
            $table->string('notes', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['type']);
        });

        Schema::create('catering_equipment_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_event_id')->constrained('catering_events')->cascadeOnDelete();
            $table->foreignId('catering_equipment_id')->constrained('catering_equipment')->cascadeOnDelete();
            $table->integer('quantity_issued')->default(0);
            $table->integer('quantity_returned')->default(0);
            $table->integer('quantity_missing')->default(0);
            $table->integer('quantity_damaged')->default(0);
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->enum('status', ['issued', 'partial', 'returned'])->default('issued');
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->index(['catering_event_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catering_equipment_issues');
        Schema::dropIfExists('catering_equipment');
    }
};
