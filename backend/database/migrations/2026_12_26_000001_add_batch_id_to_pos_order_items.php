<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records which batch lot a sale line drew from.
 *
 * The sale decrements specific FEFO batches, but only the controlled-drug
 * register remembered the lot — so a refund could restore the product aggregate
 * and still leave the batch permanently short. Storing the lot on the line lets
 * the refund return the units to exactly the batch they came from.
 *
 * Additive and nullable: existing lines keep NULL and the refund simply skips
 * the batch restore for them (aggregate stock is still restored as before).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('pos_order_items', 'batch_id')) {
            return;
        }

        Schema::table('pos_order_items', function (Blueprint $table) {
            $table->foreignId('batch_id')->nullable()->after('variant_id')
                ->constrained('product_batches')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('pos_order_items', 'batch_id')) {
            return;
        }

        Schema::table('pos_order_items', function (Blueprint $table) {
            $table->dropForeign(['batch_id']);
            $table->dropColumn('batch_id');
        });
    }
};
