<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Widen the cash-register money columns from decimal(10,2) to decimal(12,2).
 *
 * decimal(10,2) caps at Rs 99,999,999.99, so a large cash-in/cash-out (or a
 * high-turnover shift) failed the insert with SQLSTATE[22003] and the raw SQL
 * leaked to the UI. decimal(12,2) (max Rs 9,999,999,999.99) matches the newer
 * money-column convention already used by payments, accounts, customer/supplier
 * ledger entries and udhaar paid_amount.
 *
 * Additive: only widens precision, preserves every default and nullability, and
 * does not rename or drop anything.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_registers', function (Blueprint $table) {
            $table->decimal('opening_balance', 12, 2)->default(0)->change();
            $table->decimal('cash_in', 12, 2)->default(0)->change();
            $table->decimal('cash_out', 12, 2)->default(0)->change();
            $table->decimal('cash_sales', 12, 2)->default(0)->change();
            $table->decimal('card_sales', 12, 2)->default(0)->change();
            $table->decimal('mobile_sales', 12, 2)->default(0)->change();
            $table->decimal('expenses', 12, 2)->default(0)->change();
            $table->decimal('expected_balance', 12, 2)->nullable()->change();
            $table->decimal('actual_balance', 12, 2)->nullable()->change();
            $table->decimal('difference', 12, 2)->nullable()->change();
        });

        Schema::table('cash_register_entries', function (Blueprint $table) {
            $table->decimal('amount', 12, 2)->change();
        });
    }

    public function down(): void
    {
        Schema::table('cash_register_entries', function (Blueprint $table) {
            $table->decimal('amount', 10, 2)->change();
        });

        Schema::table('cash_registers', function (Blueprint $table) {
            $table->decimal('opening_balance', 10, 2)->default(0)->change();
            $table->decimal('cash_in', 10, 2)->default(0)->change();
            $table->decimal('cash_out', 10, 2)->default(0)->change();
            $table->decimal('cash_sales', 10, 2)->default(0)->change();
            $table->decimal('card_sales', 10, 2)->default(0)->change();
            $table->decimal('mobile_sales', 10, 2)->default(0)->change();
            $table->decimal('expenses', 10, 2)->default(0)->change();
            $table->decimal('expected_balance', 10, 2)->nullable()->change();
            $table->decimal('actual_balance', 10, 2)->nullable()->change();
            $table->decimal('difference', 10, 2)->nullable()->change();
        });
    }
};
