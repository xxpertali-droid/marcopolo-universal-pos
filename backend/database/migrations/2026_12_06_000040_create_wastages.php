<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Daily fresh-stock wastage tracking (bakery).
     *
     * An end-of-day wastage entry records unsold / spoiled / wasted items with a
     * reason and the lost value (qty × purchase price), so the bakery can see how
     * much fresh stock it throws away and why.
     *
     *   wastages  one row per product written off
     *
     * The `stock_adjustments.type` enum is extended with `wastage` so a wastage
     * entry can decrement the product's on-hand stock through the same audited
     * adjustment machinery (reason carries the wastage note).
     */
    public function up(): void
    {
        Schema::create('wastages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->decimal('quantity', 10, 3);
            $table->string('reason');
            $table->decimal('value', 12, 2)->default(0);
            $table->date('entry_date');
            $table->text('notes')->nullable();
            $table->string('business_type')->nullable()->index();
            $table->foreignId('entered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('entry_date');
            $table->index(['entry_date', 'reason']);
        });

        DB::statement("ALTER TABLE stock_adjustments MODIFY COLUMN type ENUM('initial','sale','adjustment','restock','refund','purchase','transfer','production','stocktake','damage','wastage') NOT NULL DEFAULT 'adjustment'");
    }

    public function down(): void
    {
        Schema::dropIfExists('wastages');

        DB::statement("ALTER TABLE stock_adjustments MODIFY COLUMN type ENUM('initial','sale','adjustment','restock','refund','purchase','transfer','production','stocktake','damage') NOT NULL DEFAULT 'adjustment'");
    }
};
