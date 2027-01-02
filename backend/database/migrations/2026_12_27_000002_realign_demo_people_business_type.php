<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Correct demo customers / suppliers whose business_type was tagged with the
 * WRONG vertical.
 *
 * BusinessTypeDemoSeeder::sale() picked the customer with `Customer::all()`
 * instead of the current vertical's set, so a sale generated while seeding
 * `medical` could attach to a `retail` customer. Those customers were then
 * stored tagged `medical` while their email says `-retail@demo.marcopolo.test`.
 *
 * Effect: the retail customer appeared in the medical list (and vice-versa),
 * because its tag — not its owning vertical — decides which business sees it.
 *
 * This migration realigns each demo row's tag with the vertical recorded in its
 * email, and moves that row's DEMO-generated orders to the same vertical so the
 * order history follows the customer instead of being orphaned in another
 * vertical's sales list. Only rows where BOTH markers are present and disagree
 * are touched; nothing is deleted and no amounts are modified.
 */
return new class extends Migration
{
    private const TYPES = [
        'retail', 'grocery', 'restaurant', 'bakery', 'medical', 'hotel',
        'catering', 'wholesale', 'electronics', 'garments', 'general',
    ];

    public function up(): void
    {
        foreach (['customers', 'suppliers'] as $table) {
            if (! DB::getSchemaBuilder()->hasTable($table) || ! DB::getSchemaBuilder()->hasColumn($table, 'business_type')) {
                continue;
            }

            foreach (self::TYPES as $owner) {
                $marker = '%-'.$owner.'@demo.marcopolo.test';

                // Ids of demo rows whose marker is this vertical but whose tag
                // is a DIFFERENT vertical.
                $ids = DB::table($table)
                    ->whereNotNull('business_type')
                    ->where('business_type', '!=', $owner)
                    ->where('email', 'like', $marker)
                    ->pluck('id')
                    ->all();

                if (empty($ids)) {
                    continue;
                }

                DB::table($table)->whereIn('id', $ids)->update(['business_type' => $owner]);

                // Demo orders generated for these rows carry client_ref DEMO-*.
                // Move them to the owning vertical so their sales history stays
                // with the customer rather than appearing under another business.
                if ($table === 'customers' && DB::getSchemaBuilder()->hasTable('pos_orders')
                    && DB::getSchemaBuilder()->hasColumn('pos_orders', 'business_type')) {
                    DB::table('pos_orders')
                        ->whereIn('customer_id', $ids)
                        ->where('client_ref', 'like', 'DEMO-%')
                        ->update(['business_type' => $owner]);
                }
            }
        }
    }

    public function down(): void
    {
        // Irreversible by design: the original (wrong) tags are not recoverable
        // and re-applying them would restore the cross-business leak.
    }
};
