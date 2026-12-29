<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Widen the purchase money columns from decimal(10,2) to decimal(12,2).
 *
 * decimal(10,2) caps at Rs 99,999,999.99, so a purchase whose line total
 * (unit_cost × quantity) exceeds that failed the insert with SQLSTATE[22003]
 * and the raw SQL leaked to the UI. quantity is validated up to 1,000,000 and
 * unit_cost has no upper bound, so a large wholesale/catering purchase can
 * easily blow past 100 million.
 *
 * decimal(12,2) (max Rs 9,999,999,999.99) matches the newer money-column
 * convention already used by payments, accounts, customer/supplier ledger
 * entries, udhaar paid_amount and the cash-register widening fix.
 *
 * Additive: only widens precision, preserves every default and nullability, and
 * does not rename or drop anything.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->decimal('subtotal', 12, 2)->default(0)->change();
            $table->decimal('tax', 12, 2)->default(0)->change();
            $table->decimal('expenses', 12, 2)->default(0)->change();
            $table->decimal('total', 12, 2)->default(0)->change();
            $table->decimal('paid_amount', 12, 2)->default(0)->change();
            $table->decimal('credit_amount', 12, 2)->default(0)->change();
        });

        Schema::table('purchase_items', function (Blueprint $table) {
            $table->decimal('unit_cost', 12, 2)->change();
            $table->decimal('line_total', 12, 2)->change();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_items', function (Blueprint $table) {
            $table->decimal('unit_cost', 10, 2)->change();
            $table->decimal('line_total', 10, 2)->change();
        });

        Schema::table('purchases', function (Blueprint $table) {
            $table->decimal('subtotal', 10, 2)->default(0)->change();
            $table->decimal('tax', 10, 2)->default(0)->change();
            $table->decimal('expenses', 10, 2)->default(0)->change();
            $table->decimal('total', 10, 2)->default(0)->change();
            $table->decimal('paid_amount', 10, 2)->default(0)->change();
            $table->decimal('credit_amount', 10, 2)->default(0)->change();
        });
    }
};
