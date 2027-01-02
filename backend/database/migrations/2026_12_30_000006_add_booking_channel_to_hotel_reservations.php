<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Booking-channel tracking on hotel reservations.
     *
     * Records where a booking came from (walk-in, direct phone, an OTA such as
     * Booking.com / Expedia / Agoda) so channel-mix reporting can attribute
     * occupancy and revenue by source.
     *
     * Additive. `booking_channel` defaults to 'direct' so existing reservations
     * are treated as direct bookings; the column is indexed for the filter.
     */
    public function up(): void
    {
        Schema::table('hotel_reservations', function (Blueprint $table) {
            $table->string('booking_channel', 30)->default('direct')->after('corporate_account_id');
            $table->index('booking_channel');
        });
    }

    public function down(): void
    {
        Schema::table('hotel_reservations', function (Blueprint $table) {
            $table->dropIndex(['booking_channel']);
            $table->dropColumn('booking_channel');
        });
    }
};
