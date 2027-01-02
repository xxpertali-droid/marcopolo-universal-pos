<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hotel reservation cancellation policy metadata.
     *
     * Tracks why/when a booking was cancelled and any cancellation fee
     * (e.g. a late-cancellation penalty). Additive — existing reservations are
     * unaffected; a cancelled row simply keeps NULLs until it is cancelled
     * through the new cancel endpoint.
     *
     *   hotel_reservations
     *     cancelled_at (nullable timestamp)
     *     cancelled_by (nullable FK users)
     *     cancel_reason (nullable string)
     *     cancellation_fee (nullable decimal)
     *
     * Additive. No data is dropped.
     */
    public function up(): void
    {
        Schema::table('hotel_reservations', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable()->after('status');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 200)->nullable()->after('cancelled_by');
            $table->decimal('cancellation_fee', 12, 2)->nullable()->after('cancel_reason');
        });
    }

    public function down(): void
    {
        Schema::table('hotel_reservations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['cancelled_at', 'cancel_reason', 'cancellation_fee']);
        });
    }
};
