<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Wholesale price levels + sales/route assignment on customers.
     *
     *   price_level     the price tier this customer is billed at (Retail,
     *                   Wholesale, Dealer); wholesale_price is used for
     *                   wholesale/dealer tiers, selling_price for retail.
     *   salesman_id     the assigned sales representative
     *   route_id        the assigned delivery route
     *   credit_due_days how many days a credit sale is due after invoicing
     *
     * All additive; existing customers default to the retail price level.
     */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->enum('price_level', ['retail', 'wholesale', 'dealer'])->default('retail')->after('group_id');
            $table->foreignId('salesman_id')->nullable()->constrained('salesmen')->nullOnDelete()->after('price_level');
            $table->foreignId('route_id')->nullable()->constrained('routes')->nullOnDelete()->after('salesman_id');
            $table->unsignedInteger('credit_due_days')->default(0)->after('credit_limit');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('salesman_id');
            $table->dropConstrainedForeignId('route_id');
            $table->dropColumn(['price_level', 'credit_due_days']);
        });
    }
};
