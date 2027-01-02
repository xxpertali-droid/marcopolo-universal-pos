<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tag every prescription with the business type it was created in, and backfill
 * legacy NULL rows from their line items' product business_type (a prescription
 * is owned by the business its medicines belong to). This is what lets the
 * prescription list and the Medical dashboard show only the active business
 * type's prescriptions (no cross-type leakage). Additive and reversible.
 *
 * Mirrors the additive pattern used for pos_orders / quotations / held_orders:
 * a prescription whose items carry no business_type stays NULL and is treated
 * as belonging (safe migration) by GuardsBusinessType.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('prescriptions', 'business_type')) {
            Schema::table('prescriptions', function (Blueprint $table) {
                $table->string('business_type')->nullable()->after('status')->index();
            });
        }

        // Backfill: derive each prescription's business_type from its first item
        // whose product carries a business_type (legacy rows created before tagging).
        $rows = DB::table('prescriptions')->whereNull('business_type')->get(['id', 'items']);
        $productTypes = DB::table('products')->pluck('business_type', 'id');
        $byId = [];

        foreach ($rows as $row) {
            $items = json_decode($row->items, true) ?: [];
            foreach ($items as $item) {
                $pid = $item['product_id'] ?? null;
                $type = $pid !== null ? ($productTypes[$pid] ?? null) : null;
                if (! empty($type)) {
                    $byId[$row->id] = $type;
                    break;
                }
            }
        }

        foreach ($byId as $id => $type) {
            DB::table('prescriptions')->where('id', $id)->update(['business_type' => $type]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('prescriptions', 'business_type')) {
            Schema::table('prescriptions', function (Blueprint $table) {
                $table->dropColumn('business_type');
            });
        }
    }
};
