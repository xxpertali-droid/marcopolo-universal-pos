<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-supplier payment terms.
 *
 * Mirrors `customers.credit_due_days` (and the hotel corporate account's
 * `payment_terms_days`): how many days after the purchase date the supplier's
 * invoice becomes due. A purchase that is not given an explicit `due_date` now
 * defaults to `purchase_date + supplier.payment_terms_days`.
 *
 * Additive and backward-compatible; `payment_terms_days` defaults to 0 (no terms
 * negotiated / due on receipt), which preserves the historical behaviour of a
 * null `due_date`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->unsignedInteger('payment_terms_days')->default(0)->after('group_id');
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn('payment_terms_days');
        });
    }
};
