<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scope the catering equipment fleet to its owning vertical.
 *
 * The fleet (deg, crockery, tents, chairs…) is NOT event-scoped, so without a
 * `business_type` tag it would be shared between the catering and hotel
 * verticals (both enable `module:events`). The event-scoped sub-resources
 * (staff assignments, equipment issues, deliveries, payments) are scoped via
 * their parent `catering_events.business_type` — only the fleet needs its own
 * tag. Additive; NULL (legacy) rows remain shared, matching every other
 * vertical record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catering_equipment', function (Blueprint $table) {
            $table->string('business_type')->nullable()->after('id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('catering_equipment', function (Blueprint $table) {
            $table->dropColumn('business_type');
        });
    }
};
