<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Garments exchange / return records (against the original invoice).
     *
     * An exchange swaps a sold variant for another (or a return refunds it).
     * The price difference is either collected from or refunded to the customer;
     * when the exchange happens after the configured policy period an admin
     * override must be recorded. The original sale line stays intact so the
     * sales history and reports remain accurate.
     *
     *   garments_exchanges
     *     id, pos_order_id, pos_order_item_id, product_id, variant_id,
     *     exchange_type (exchange|return), reason, exchanged_with_variant_id,
     *     price_difference, refund_amount, collected_amount,
     *     is_override, override_by, status (approved|reversed), business_type, created_by
     *
     * Additive. No existing table is altered.
     */
    public function up(): void
    {
        Schema::create('garments_exchanges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_order_id')->nullable()->constrained('pos_orders')->nullOnDelete();
            $table->foreignId('pos_order_item_id')->nullable()->constrained('pos_order_items')->nullOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->enum('exchange_type', ['exchange', 'return'])->default('exchange');
            $table->string('reason')->nullable();
            $table->foreignId('exchanged_with_variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->decimal('price_difference', 12, 2)->default(0);
            $table->decimal('refund_amount', 12, 2)->default(0);
            $table->decimal('collected_amount', 12, 2)->default(0);
            $table->boolean('is_override')->default(false);
            $table->foreignId('override_by')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('status', ['approved', 'reversed'])->default('approved');
            $table->string('business_type')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('pos_order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('garments_exchanges');
    }
};
