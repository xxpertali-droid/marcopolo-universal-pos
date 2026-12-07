<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hotel integrity + performance indexes.
     *
     * 1. `hotel_folio_items(folio_id, source_order_id)` unique — makes the
     *    "charge to room" idempotency check atomic (a POS order can never be
     *    charged to a folio twice). `source_order_id` is nullable (manual
     *    charges), and MySQL treats NULLs as distinct, so multiple manual lines
     *    per folio remain allowed.
     * 2. `hotel_folios(reservation_id)` unique — one folio per reservation, so
     *    `updateOrCreate`/check-out can never produce a duplicate bill.
     * 3. `hotel_reservations(room_id, status, check_in)` — serves the double-
     *    booking overlap check and the calendar grid.
     * 4. `hotel_reservations(status, check_in)` — the occupancy report.
     * 5. `hotel_housekeeping_tasks(room_id, status)` — the housekeeping board.
     *
     * All additive. No data is dropped or changed.
     */
    public function up(): void
    {
        Schema::table('hotel_folio_items', function (Blueprint $table) {
            $table->unique(['folio_id', 'source_order_id'], 'hotel_folio_items_folio_source_unique');
        });

        Schema::table('hotel_folios', function (Blueprint $table) {
            $table->unique('reservation_id');
        });

        Schema::table('hotel_reservations', function (Blueprint $table) {
            $table->index(['room_id', 'status', 'check_in'], 'hotel_reservations_room_status_checkin');
            $table->index(['status', 'check_in'], 'hotel_reservations_status_checkin');
        });

        Schema::table('hotel_housekeeping_tasks', function (Blueprint $table) {
            $table->index(['room_id', 'status'], 'hotel_housekeeping_room_status');
        });
    }

    public function down(): void
    {
        Schema::table('hotel_housekeeping_tasks', function (Blueprint $table) {
            $table->dropIndex('hotel_housekeeping_room_status');
        });

        Schema::table('hotel_reservations', function (Blueprint $table) {
            $table->dropIndex('hotel_reservations_room_status_checkin');
            $table->dropIndex('hotel_reservations_status_checkin');
        });

        Schema::table('hotel_folios', function (Blueprint $table) {
            $table->dropUnique(['reservation_id']);
        });

        Schema::table('hotel_folio_items', function (Blueprint $table) {
            $table->dropUnique('hotel_folio_items_folio_source_unique');
        });
    }
};
