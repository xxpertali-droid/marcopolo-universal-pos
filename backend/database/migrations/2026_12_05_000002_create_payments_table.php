<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-sale payment lines. A sale may settle through several methods at
     * once (split payment) — cash + card + mobile wallet — so `payments` is
     * the 1:N side of the sale→payment relationship while `pos_orders`
     * keeps its `payment_method` column for backward compatibility (it
     * records the primary/dominant method).
     *
     * `cash_register_id` links the payment to the shift that took it so
     * drawer reconciliation can attribute tenders precisely.
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_method_id')->constrained()->restrictOnDelete();
            $table->foreignId('cash_register_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('amount', 12, 2);
            $table->decimal('change_amount', 12, 2)->default(0);
            $table->enum('status', ['paid', 'refunded', 'voided'])->default('paid');
            $table->string('reference')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index('pos_order_id');
            $table->index('payment_method_id');
            $table->index('cash_register_id');
            $table->index('paid_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
