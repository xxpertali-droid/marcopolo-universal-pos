<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inventory batches (with expiry) and serial numbers.
 *
 * Batches: a lot of stock received together with its own quantity, optional
 * expiry date and cost. Sales of a batch-tracked product decrement batches in
 * FIFO order (oldest expiry first). Most relevant for medical/pharmacy and
 * bakery (expiry-driven).
 *
 * Serials: unique identifiers for electronics/serial-tracked items. A serial is
 * either in stock, sold (linked to an order item) or returned. Sales may name
 * the serials being sold on a line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('purchase_id')->nullable()->constrained('purchases')->nullOnDelete();
            $table->string('batch_number')->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('cost_price', 10, 2)->nullable();
            $table->integer('quantity')->default(0);
            $table->timestamp('received_at')->nullable();
            $table->timestamps();

            $table->index('product_id');
        });

        Schema::create('product_serials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('product_batch_id')->nullable()->constrained('product_batches')->nullOnDelete();
            $table->string('serial_number')->unique();
            $table->string('status')->default('in_stock'); // in_stock | sold | returned
            $table->foreignId('pos_order_item_id')->nullable()->constrained('pos_order_items')->nullOnDelete();
            $table->timestamps();

            $table->index('product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_serials');
        Schema::dropIfExists('product_batches');
    }
};
