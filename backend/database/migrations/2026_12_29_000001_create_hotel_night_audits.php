<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hotel night audit (daily close).
     *
     * The night audit is the PMS daily-close operation: for a business date it
     * snapshots occupancy, arrivals/departures/no-shows, revenue from folios
     * settled that day and any outstanding (open) folio balances. One row per
     * business date — the unique index makes re-running the audit for the same
     * day idempotent (it updates the snapshot, it never double-posts charges).
     *
     *   hotel_night_audits
     *     id, business_date (unique), status (open/closed),
     *     opened_by, closed_by, opened_at, closed_at,
     *     total_rooms, occupied_rooms, occupancy_rate,
     *     arrivals, departures, no_shows, checked_in,
     *     room_revenue, extras_revenue, total_revenue,
     *     payments_total, outstanding_total, adr, revpar,
     *     notes
     *
     * Additive. No existing table is altered.
     */
    public function up(): void
    {
        Schema::create('hotel_night_audits', function (Blueprint $table) {
            $table->id();
            $table->date('business_date')->unique();
            $table->enum('status', ['open', 'closed'])->default('open');
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();

            $table->unsignedInteger('total_rooms')->default(0);
            $table->unsignedInteger('occupied_rooms')->default(0);
            $table->decimal('occupancy_rate', 5, 1)->default(0);
            $table->unsignedInteger('arrivals')->default(0);
            $table->unsignedInteger('departures')->default(0);
            $table->unsignedInteger('no_shows')->default(0);
            $table->unsignedInteger('checked_in')->default(0);

            $table->decimal('room_revenue', 14, 2)->default(0);
            $table->decimal('extras_revenue', 14, 2)->default(0);
            $table->decimal('total_revenue', 14, 2)->default(0);
            $table->decimal('payments_total', 14, 2)->default(0);
            $table->decimal('outstanding_total', 14, 2)->default(0);
            $table->decimal('adr', 12, 2)->default(0);
            $table->decimal('revpar', 12, 2)->default(0);

            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotel_night_audits');
    }
};
