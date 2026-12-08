<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-item KOT station routing.
     *
     * A product (menu item) may be routed to a specific kitchen station (kitchen,
     * grill/BBQ, bar). When it is set, the KOT for a line is printed on that
     * station's ticket instead of the order-wide default station. Null means the
     * line follows the order's requested station (or a single open-kitchen
     * ticket). Additive — existing products are unaffected.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('kitchen_station_id')->nullable()
                ->after('is_controlled')
                ->constrained('kitchen_stations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('kitchen_station_id');
        });
    }
};
