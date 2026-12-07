<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Track the promotion discount applied at billing. `promotion_discount`
     * reduces the taxable amount (bill-level, like the manual discount);
     * `promotion_id` records the (highest-value) promotion that fired, for the
     * promotion performance report. Additive — existing orders default to 0.
     */
    public function up(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->decimal('promotion_discount', 10, 2)->default(0)->after('discount_amount');
            $table->foreignId('promotion_id')->nullable()->constrained('promotions')->nullOnDelete()->after('promotion_discount');
        });
    }

    public function down(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('promotion_id');
            $table->dropColumn('promotion_discount');
        });
    }
};
