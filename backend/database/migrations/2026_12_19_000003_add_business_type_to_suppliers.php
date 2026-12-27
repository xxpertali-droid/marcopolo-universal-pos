<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tag suppliers with the business type that owns them, and backfill legacy NULL
 * rows from their purchase history so lists, payables and reports can be scoped
 * to the active business type (no cross-business supplier reuse).
 *
 * A supplier with purchases in MORE THAN ONE business type is left NULL — a
 * genuinely shared supplier book that belongs to every scope (the documented
 * "safe migration" behaviour, same as Setting::activeBusinessScope()). Only a
 * supplier created under ONE business (or whose entire history is one business)
 * is tagged, so a client acting under business A can never reach business B's
 * supplier by ID. Additive and reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->string('business_type')->nullable()->after('address')->index();
        });

        // Backfill: a supplier whose purchases all belong to ONE business type
        // is tagged with it. A supplier with purchases in multiple businesses
        // stays NULL and belongs to every scope. A supplier with no purchases
        // stays NULL (adoptable by the first business that uses it).
        $supplierIds = DB::table('suppliers')->whereNull('business_type')->pluck('id');
        foreach ($supplierIds as $id) {
            $types = DB::table('purchases')
                ->join('purchase_items', 'purchase_items.purchase_id', '=', 'purchases.id')
                ->join('products', 'products.id', '=', 'purchase_items.product_id')
                ->where('purchases.supplier_id', $id)
                ->whereNotNull('products.business_type')
                ->distinct()
                ->pluck('products.business_type');

            if ($types->count() === 1) {
                DB::table('suppliers')->where('id', $id)->update(['business_type' => $types->first()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropIndex(['business_type']);
            $table->dropColumn('business_type');
        });
    }
};
