<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Adopt legacy (untagged) products and categories into the currently active
     * business type so strict business-type isolation can be enforced.
     *
     * Records created before business-type tagging have `business_type IS NULL`.
     * Tagging them with the active vertical assigns them to the live business
     * WITHOUT deleting or mixing any data: historical transactions keep their
     * product relationships (the products still exist, now tagged). A fresh
     * install that has never chosen a vertical falls back to the safe default
     * (restaurant).
     */
    public function up(): void
    {
        $active = DB::table('settings')->where('key', 'business_type')->value('value');
        $active = $active ?: \App\Support\BusinessType::DEFAULT;

        if (! \App\Support\BusinessType::isValid($active)) {
            $active = \App\Support\BusinessType::DEFAULT;
        }

        DB::table('products')->whereNull('business_type')->update(['business_type' => $active]);
        DB::table('categories')->whereNull('business_type')->update(['business_type' => $active]);
    }

    public function down(): void
    {
        // Intentionally no-op: never untag adopted records on rollback.
    }
};
