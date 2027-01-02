<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add retail membership-tier fields to customer groups.
 *
 * A customer group already carries `discount_percent` (tier pricing applied at
 * billing via Customer::priceFor) and `credit_limit`. This adds the two fields
 * that complete a retail membership tier:
 *   - loyalty_multiplier: points earned by a member of this tier are multiplied
 *     (e.g. a VIP tier at 1.5 earns 50% more points than the base rate).
 *   - tier_min_spend: the lifetime-spend threshold a customer must cross to be
 *     auto-promoted into this tier (0 / null = manual assignment only).
 * Backward compatible — existing groups default to a 1.0 multiplier and no
 * automatic tier threshold.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_groups', function (Blueprint $table) {
            $table->decimal('loyalty_multiplier', 8, 4)->default(1.0000)->after('discount_percent');
            $table->decimal('tier_min_spend', 15, 2)->nullable()->after('loyalty_multiplier');
        });
    }

    public function down(): void
    {
        Schema::table('customer_groups', function (Blueprint $table) {
            $table->dropColumn(['loyalty_multiplier', 'tier_min_spend']);
        });
    }
};
