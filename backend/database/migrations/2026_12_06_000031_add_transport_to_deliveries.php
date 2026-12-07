<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Delivery challan + transport details on the deliveries table.
     * Additive — existing deliveries carry no transport info until filled.
     */
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->string('challan_number')->nullable()->after('id');
            $table->string('bilty_number')->nullable();
            $table->string('transporter')->nullable();
            $table->string('vehicle_number')->nullable();
            $table->decimal('freight', 10, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropColumn(['challan_number', 'bilty_number', 'transporter', 'vehicle_number', 'freight']);
        });
    }
};
