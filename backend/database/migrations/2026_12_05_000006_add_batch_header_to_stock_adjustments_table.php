<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Turn `stock_adjustments` into a header that can own line items.
     *
     * The table historically stored ONE adjustment per row with its product
     * columns directly on the row. To support a batch adjustment (many
     * products in one document) those line columns become nullable and the
     * document may carry `branch_id` / `reference` / `notes` instead. Legacy
     * rows keep their values untouched — nothing is renamed or deleted.
     */
    public function up(): void
    {
        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->dropForeign(['product_id']);
        });

        // Line-level columns become optional so a header-only (batch) row works.
        DB::statement('ALTER TABLE stock_adjustments MODIFY product_id BIGINT UNSIGNED NULL');
        DB::statement('ALTER TABLE stock_adjustments MODIFY quantity_change INT NULL');
        DB::statement('ALTER TABLE stock_adjustments MODIFY stock_before INT NULL');
        DB::statement('ALTER TABLE stock_adjustments MODIFY stock_after INT NULL');

        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->foreign('product_id')->references('id')->on('products')->nullOnDelete();
            $table->unsignedBigInteger('branch_id')->nullable()->after('product_id')->index();
            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
            $table->string('reference')->nullable()->after('reason');
            $table->string('notes')->nullable()->after('reference');
        });
    }

    public function down(): void
    {
        // Reverse additively without forcing NOT NULL back (rollback must never
        // fail on header-only rows created by this feature, or delete them).
        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
            $table->dropIndex(['branch_id']);
            $table->dropColumn(['branch_id', 'reference', 'notes']);
            $table->dropForeign(['product_id']);
        });

        Schema::table('stock_adjustments', function (Blueprint $table) {
            $table->foreign('product_id')->references('id')->on('products')->nullOnDelete();
        });
    }
};
