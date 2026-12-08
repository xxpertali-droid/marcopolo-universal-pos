<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Track when a table entered `cleaning` so the automatic cleaning step can
     * release it back to `available` after the configured duration. Additive —
     * existing tables keep their current status.
     */
    public function up(): void
    {
        Schema::table('restaurant_tables', function (Blueprint $table) {
            $table->timestamp('cleaning_started_at')->nullable()->after('position_y');
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_tables', function (Blueprint $table) {
            $table->dropColumn('cleaning_started_at');
        });
    }
};
