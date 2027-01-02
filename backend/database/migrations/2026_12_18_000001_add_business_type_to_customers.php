<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tag customers with the business type that owns them, and backfill legacy NULL
 * rows from their order history so lists, searches and order creation can be
 * scoped to the active business type (no cross-business customer reuse).
 *
 * A customer with orders in MORE THAN ONE business type is left NULL — it is a
 * genuinely shared customer book and belongs to every scope (the documented
 * "safe migration" behaviour, same as Setting::activeBusinessScope()). Only a
 * customer created under ONE business (or whose entire history is one business)
 * is tagged, so a client acting under business A can never reference business
 * B's customer by ID. Additive and reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('business_type')->nullable()->after('address')->index();
        });

        // Backfill: a customer whose orders all belong to ONE business type is
        // tagged with it. A customer with orders in multiple businesses (a shared
        // customer book) stays NULL and belongs to every scope. A customer with no
        // orders stays NULL (adoptable by the first business that uses it).
        $customerIds = DB::table('customers')->whereNull('business_type')->pluck('id');
        foreach ($customerIds as $id) {
            $types = DB::table('pos_orders')
                ->where('customer_id', $id)
                ->whereNotNull('business_type')
                ->distinct()
                ->pluck('business_type');

            if ($types->count() === 1) {
                DB::table('customers')->where('id', $id)->update(['business_type' => $types->first()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(['business_type']);
            $table->dropColumn('business_type');
        });
    }
};
