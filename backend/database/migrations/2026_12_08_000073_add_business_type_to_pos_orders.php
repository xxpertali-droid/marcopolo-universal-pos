<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tag every POS order with the business type it was created in, and backfill
 * legacy NULL rows from their line items' product business_type. This is what
 * lets lists, the kitchen display, dashboards and reports show only the active
 * business type's records (no cross-type leakage). Additive and reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->string('business_type')->nullable()->after('branch_id')->index();
        });

        // Backfill: derive each order's business_type from its first item whose
        // product carries a business_type (legacy rows created before tagging).
        DB::table('pos_orders as o')
            ->whereNull('o.business_type')
            ->update([
                'business_type' => DB::raw(
                    '(SELECT p.business_type FROM pos_order_items i '
                    . 'JOIN products p ON p.id = i.product_id '
                    . 'WHERE i.pos_order_id = o.id AND p.business_type IS NOT NULL LIMIT 1)'
                ),
            ]);
    }

    public function down(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropColumn('business_type');
        });
    }
};
