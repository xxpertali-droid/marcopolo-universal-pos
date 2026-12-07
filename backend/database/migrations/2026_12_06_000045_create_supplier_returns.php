<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Return of near-expiry / expired stock to the supplier (pharmacy).
     *
     * A supplier return is a credit-note-style reversal: the stock is written
     * back out of the product (and its batch), the batch quantity is reduced,
     * and the item carries its cost price so the credit value is accurate.
     *
     *   supplier_returns       header (supplier, date, reason, credit note no.)
     *   supplier_return_items  per-product/batch lines + cost + reason
     *
     * Additive. No existing table is altered.
     */
    public function up(): void
    {
        Schema::create('supplier_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->string('return_number')->unique();
            $table->date('entry_date');
            $table->string('reason');
            $table->decimal('total', 12, 2)->default(0);
            $table->enum('status', ['pending', 'credited', 'completed'])->default('pending');
            $table->string('credit_note_no', 64)->nullable();
            $table->string('business_type')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['supplier_id', 'entry_date']);
        });

        Schema::create('supplier_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_return_id')->constrained('supplier_returns')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('product_batch_id')->nullable()->constrained('product_batches')->nullOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->decimal('cost_price', 12, 2);
            $table->decimal('total', 12, 2);
            $table->string('reason')->nullable();
            $table->timestamps();

            $table->index('product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_return_items');
        Schema::dropIfExists('supplier_returns');
    }
};
