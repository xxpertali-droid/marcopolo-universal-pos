<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Electronics — trade-in / exchange.
 *
 * A trade-in records a customer handing in an old device (serial/IMEI) for a
 * trade value that is applied against a new (or replacement) product. The
 * resulting sale may be linked (pos_order_id). mode = trade_in (old → new
 * product) or exchange (two units of the same product line swapped, e.g. a
 * defect replacement).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trade_ins', function (Blueprint $table) {
            $table->id();
            $table->string('trade_number', 40)->unique();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name', 150);
            $table->string('customer_phone', 30)->nullable();
            $table->foreignId('old_product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('old_product_name', 150);
            $table->foreignId('old_serial_id')->nullable()->constrained('product_serials')->nullOnDelete();
            $table->string('old_serial_number', 80)->nullable();
            $table->decimal('trade_value', 12, 2)->default(0);
            $table->foreignId('new_product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('new_product_name', 150)->nullable();
            $table->foreignId('new_serial_id')->nullable()->constrained('product_serials')->nullOnDelete();
            $table->string('new_serial_number', 80)->nullable();
            $table->decimal('price_difference', 12, 2)->default(0);
            $table->string('mode', 20)->default('trade_in'); // trade_in | exchange
            $table->foreignId('pos_order_id')->nullable()->constrained('pos_orders')->nullOnDelete();
            $table->string('status', 20)->default('completed'); // completed | void
            $table->string('business_type', 40)->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status');
            $table->index('customer_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trade_ins');
    }
};
