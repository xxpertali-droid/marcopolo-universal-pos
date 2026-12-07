<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Product variants (e.g. size/colour combinations for clothing, footwear,
 * electronics SKUs). A variant carries its own optional price overrides, its
 * own barcode/SKU and its own stock quantity. Sales may reference a variant
 * (see OrderController::store) so the POS can sell a specific variant and
 * decrement the right stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('name'); // e.g. "Red / M"
            $table->string('sku')->nullable();
            $table->string('barcode')->nullable();
            $table->decimal('price', 10, 2)->nullable();           // overrides selling price
            $table->decimal('purchase_price', 10, 2)->nullable();  // overrides purchase price
            $table->integer('stock_quantity')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('product_id');
        });

        // A sale line may reference the specific variant that was sold.
        Schema::table('pos_order_items', function (Blueprint $table) {
            $table->foreignId('variant_id')->nullable()->after('product_id')->constrained('product_variants')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pos_order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('variant_id');
        });
        Schema::dropIfExists('product_variants');
    }
};
