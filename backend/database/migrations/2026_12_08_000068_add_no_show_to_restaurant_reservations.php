<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add the `no_show` value to the restaurant reservation status enum so a
 * booking whose guest never arrived can be marked and its table released.
 * Additive and reversible — no existing value is removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurant_reservations', function (Blueprint $table) {
            $table->enum('status', ['reserved', 'seated', 'completed', 'cancelled', 'no_show'])->default('reserved')->change();
        });
    }

    public function down(): void
    {
        Schema::table('restaurant_reservations', function (Blueprint $table) {
            $table->enum('status', ['reserved', 'seated', 'completed', 'cancelled'])->default('reserved')->change();
        });
    }
};
