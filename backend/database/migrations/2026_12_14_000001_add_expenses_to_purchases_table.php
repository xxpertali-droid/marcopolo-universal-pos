<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add landed-cost extras (freight, customs, handling) and a wireable tax line
 * to purchases. Both default to 0 so existing records and the historical
 * "subtotal = total" behaviour are unchanged; the purchase total becomes
 * subtotal + tax + expenses, and the supplier payable / AP and INVENTORY
 * postings already key off `total`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->decimal('expenses', 10, 2)->default(0)->after('tax');
        });
    }

    public function down(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->dropColumn('expenses');
        });
    }
};
