<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Extend the stock-adjustment type enum to accept batch-document types
     * (stocktake / damage) alongside the legacy single-product types. Existing
     * rows are unaffected — this only widens the allowed values.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE stock_adjustments MODIFY COLUMN type ENUM('initial','sale','adjustment','restock','refund','purchase','transfer','production','stocktake','damage') NOT NULL DEFAULT 'adjustment'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE stock_adjustments MODIFY COLUMN type ENUM('initial','sale','adjustment','restock','refund','purchase','transfer','production') NOT NULL DEFAULT 'adjustment'");
    }
};
