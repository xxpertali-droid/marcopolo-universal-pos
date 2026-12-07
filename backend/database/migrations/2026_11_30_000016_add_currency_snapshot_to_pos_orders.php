<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Record the display-currency snapshot on every sale.
 *
 * Amounts are STORED in the business base currency and are never rewritten, so
 * a sale keeps its original base total even when the display currency or its
 * rate later changes. These two columns record WHAT the cashier actually saw
 * (the display currency + the exchange rate in force at the moment of sale) so
 * a receipt/report/refund can reproduce the original displayed amount and so a
 * foreign-currency input is never silently reinterpreted as base.
 *
 * Existing orders were recorded in the base currency (their display conversion
 * was computed on the fly), so the backfill snapshots the base currency at a
 * 1:1 rate — stored values are never modified.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->string('currency', 3)->nullable()->after('payment_method');
            $table->decimal('exchange_rate', 12, 6)->nullable()->after('currency');
        });

        // Backfill historical rows with the business base currency @ 1:1.
        $base = DB::table('settings')->where('key', 'base_currency')->value('value');
        $base = is_string($base) && $base !== '' ? strtoupper($base) : 'PKR';
        DB::table('pos_orders')
            ->whereNull('currency')
            ->update(['currency' => $base, 'exchange_rate' => 1.0]);
    }

    public function down(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropColumn(['currency', 'exchange_rate']);
        });
    }
};
