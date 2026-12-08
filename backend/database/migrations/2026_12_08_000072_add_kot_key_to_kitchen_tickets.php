<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Idempotent "send to kitchen".
     *
     * A client that retries a failed send (network/printer) passes the same
     * `kot_key`. When a ticket carrying that key already exists for the order it
     * is returned instead of creating a duplicate KOT, so an offline/retry path
     * can never double-fire the kitchen. Additive — existing tickets keep NULL.
     */
    public function up(): void
    {
        Schema::table('kitchen_tickets', function (Blueprint $table) {
            $table->string('kot_key', 64)->nullable()->after('kot_number');
            $table->index(['pos_order_id', 'kot_key']);
        });
    }

    public function down(): void
    {
        Schema::table('kitchen_tickets', function (Blueprint $table) {
            $table->dropIndex(['pos_order_id', 'kot_key']);
            $table->dropColumn('kot_key');
        });
    }
};
