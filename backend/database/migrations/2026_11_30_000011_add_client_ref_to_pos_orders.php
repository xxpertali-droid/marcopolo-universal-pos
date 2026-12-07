<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Client-generated idempotency key: an offline POS generates a UUID per
        // order attempt; if a sync retry re-sends it we return the existing
        // order instead of creating a duplicate transaction.
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->string('client_ref', 64)->nullable()->unique()->after('order_number');
        });
    }

    public function down(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropUnique(['client_ref']);
            $table->dropColumn('client_ref');
        });
    }
};
