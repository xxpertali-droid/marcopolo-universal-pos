<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `tracks_stock` marks whether a product's on-hand stock is meaningful.
     *
     * Per-head catering services (packages, menus, staff, valet) and general
     * services (consultation, setup, maintenance, ...) are NOT physical
     * inventory — a "Birthday Package (per head)" is sold per guest and never
     * consumes a countable unit. Stock tracking for them is meaningless and,
     * worse, blocks legitimate sales (the POS refuses a line whose available
     * stock is below the requested quantity, so a 0-stock service could never
     * be sold) and lets the demo seeder push them negative.
     *
     * When `tracks_stock` is false the product is always sellable, is never
     * stock-validated or decremented on sale, and never surfaces low-stock /
     * out-of-stock UI. The flag is additive: existing products default to TRUE
     * (fully stock-tracked), so no existing behavior changes.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('tracks_stock')->default(true)->after('stock_quantity')->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['tracks_stock']);
            $table->dropColumn('tracks_stock');
        });
    }
};
