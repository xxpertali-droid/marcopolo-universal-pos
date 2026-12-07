<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Grocery POS line extensions for weighable / multi-unit sales.
     *
     *   weight_kg       the weighed amount (kg) when the line is a loose/weighable sale
     *   product_unit_id the selling unit chosen for a multi-unit product
     *   unit_quantity   the quantity in that chosen unit (e.g. 2 "dozen")
     *
     * `quantity` on the line stays the BASE-unit quantity (used for stock
     * decrement and every existing report), and `unit_price` stays the price
     * per BASE unit, so line_total = unit_price × quantity always holds.
     * These three columns carry the display/source info; additive only.
     */
    public function up(): void
    {
        Schema::table('pos_order_items', function (Blueprint $table) {
            $table->decimal('weight_kg', 12, 3)->nullable()->after('quantity');
            $table->foreignId('product_unit_id')->nullable()->constrained('product_units')->nullOnDelete()->after('weight_kg');
            $table->decimal('unit_quantity', 12, 3)->nullable()->after('product_unit_id');
        });

        // Widen the base quantity columns so fractional (weighable / loose) stock
        // and sale quantities are stored exactly. Widening is lossless for the
        // existing integer values, so no data changes and every report still sums.
        Schema::table('pos_order_items', function (Blueprint $table) {
            $table->decimal('quantity', 12, 3)->change();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->decimal('stock_quantity', 12, 3)->change();
        });

        Schema::table('stock_adjustments', function (Blueprint $table) {
            // A batch-adjustment header carries no single quantity_change (its
            // lines do), so these stay nullable like the original definition.
            $table->decimal('quantity_change', 12, 3)->nullable()->change();
            $table->decimal('stock_before', 12, 3)->nullable()->change();
            $table->decimal('stock_after', 12, 3)->nullable()->change();
        });

        Schema::table('stock_adjustment_items', function (Blueprint $table) {
            $table->decimal('quantity_change', 12, 3)->nullable()->change();
            $table->decimal('stock_before', 12, 3)->nullable()->change();
            $table->decimal('stock_after', 12, 3)->nullable()->change();
        });

        Schema::table('branch_stock', function (Blueprint $table) {
            $table->decimal('quantity', 12, 3)->change();
        });
    }

    public function down(): void
    {
        Schema::table('pos_order_items', function (Blueprint $table) {
            $table->decimal('quantity', 10, 0)->change();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->integer('stock_quantity')->change();
        });

        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->integer('quantity_change')->change();
            $table->integer('stock_before')->change();
            $table->integer('stock_after')->change();
        });

        Schema::table('stock_adjustment_items', function (Blueprint $table) {
            $table->integer('quantity_change')->change();
            $table->integer('stock_before')->change();
            $table->integer('stock_after')->change();
        });

        Schema::table('branch_stock', function (Blueprint $table) {
            $table->integer('quantity')->change();
        });

        Schema::table('pos_order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_unit_id');
            $table->dropColumn(['weight_kg', 'unit_quantity']);
        });
    }
};
