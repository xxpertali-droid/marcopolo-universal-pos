<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backfill business_type on demo customers / suppliers created before the
 * demo seeder tagged them.
 *
 * Setting::activeBusinessScope() deliberately treats an untagged (NULL) row as
 * belonging to EVERY business, so that adding the column never hides existing
 * data. That rule is right for real, single-tenant installs — but the demo
 * seeder created one customer/supplier set per vertical WITHOUT tagging them,
 * so every vertical's Customers/Suppliers list showed all eleven verticals'
 * records at once (the reported "Grocery shows medical customers" bug).
 *
 * Each demo row's owning vertical is recorded in its email by convention:
 *
 *     customer3-grocery@demo.marcopolo.test  ->  grocery
 *
 * This migration derives business_type from that marker. Rows whose email does
 * not match the convention (real customers, platform users) are left NULL and
 * keep the documented shared behaviour. Only NULL rows are touched; nothing is
 * deleted and no other column is modified.
 */
return new class extends Migration
{
    /** The business types the demo seeder generates, plus the platform default. */
    private const TYPES = [
        'retail', 'grocery', 'restaurant', 'bakery', 'medical', 'hotel',
        'catering', 'wholesale', 'electronics', 'garments', 'general',
    ];

    public function up(): void
    {
        foreach (['customers', 'suppliers'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'business_type')) {
                continue;
            }

            foreach (self::TYPES as $type) {
                // Match only the demo convention, anchored to the end of the
                // local part so a real address like "sales-grocery@corp.example"
                // (different domain) is never misclassified.
                DB::table($table)
                    ->whereNull('business_type')
                    ->where('email', 'like', '%'.'-'.$type.'@demo.marcopolo.test')
                    ->update(['business_type' => $type]);
            }
        }
    }

    public function down(): void
    {
        // Intentionally irreversible: untagging would re-introduce the
        // cross-business leak this migration fixes. The rows themselves are
        // never deleted.
    }
};
