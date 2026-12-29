<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quantity discounts / Buy One Get One on promotions (Retail).
     *
     * Extends the existing promotions table so a promotion can also carry a
     * "buy X get Y" rule or a quantity-tier discount, in addition to the
     * existing percent/fixed discounts:
     *
     *   kind              'standard' (existing) | 'bogo' | 'quantity_tier'
     *   buy_qty           for bogo: units the customer must buy
     *   get_qty           for bogo: free units received (proportional to buys)
     *   min_quantity      for quantity_tier: units at which the discount applies
     *
     * All additive with safe defaults, so existing promotions behave exactly
     * as before (kind = 'standard').
     */
    public function up(): void
    {
        Schema::table('promotions', function (Blueprint $table) {
            $table->string('kind', 24)->default('standard')->after('discount_type');
            $table->unsignedInteger('buy_qty')->nullable()->after('discount_value');
            $table->unsignedInteger('get_qty')->nullable()->after('buy_qty');
            $table->unsignedInteger('min_quantity')->nullable()->after('get_qty');
        });
    }

    public function down(): void
    {
        Schema::table('promotions', function (Blueprint $table) {
            $table->dropColumn(['kind', 'buy_qty', 'get_qty', 'min_quantity']);
        });
    }
};
