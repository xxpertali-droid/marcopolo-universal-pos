<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store-wise inventory ledger. This is the canonical per-store×per-product
     * stock balance, extending the existing per-branch allocation
     * (`branch_stock`) with the fields a store manager needs:
     *
     *  - `quantity`          units physically on hand at this store
     *  - `reserved_quantity` units committed to open/held orders (not sellable)
     *  - `reorder_level`     threshold at which the store should restock
     *
     * A store's sellable quantity is `quantity - reserved_quantity`.
     *
     * NOTE: this is the NEW store-wise source of truth. The legacy
     * `products.stock_quantity` (global pool) and `branch_stock` (per-branch
     * allocation) are left untouched so existing endpoints keep working; the
     * new inventory endpoints operate on this table exclusively so stock is
     * never double-counted across the two paths.
     */
    public function up(): void
    {
        Schema::create('inventory', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->integer('quantity')->default(0);
            $table->integer('reserved_quantity')->default(0);
            $table->integer('reorder_level')->default(0);
            $table->timestamps();

            $table->unique(['branch_id', 'product_id']);
            $table->index('product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory');
    }
};
