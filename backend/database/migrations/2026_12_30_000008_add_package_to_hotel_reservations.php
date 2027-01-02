<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Link a hotel reservation to a package.
     *
     * Additive. `package_id` is nullable so a plain room booking is unaffected;
     * when set, the reservation is priced from the package (see the reservation
     * controller's rate resolution) and the package is surfaced on the booking.
     */
    public function up(): void
    {
        Schema::table('hotel_reservations', function (Blueprint $table) {
            $table->foreignId('package_id')
                ->nullable()
                ->after('booking_channel')
                ->constrained('hotel_packages')
                ->nullOnDelete();
            $table->index('package_id');
        });
    }

    public function down(): void
    {
        Schema::table('hotel_reservations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('package_id');
        });
    }
};
