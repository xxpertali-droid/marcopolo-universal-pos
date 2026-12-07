<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Custom cake orders + advance payments (bakery).
     *
     * A cake order is a made-to-order item with its own detail (flavour, weight,
     * design notes, message, optional reference photo) and a delivery/pickup
     * schedule. It is a booking record, separate from a POS sale, that carries
     * its own price and advance so the balance can be collected on delivery.
     *
     *   cake_orders          the order detail + status lifecycle
     *   cake_order_payments  the advance / final / refund payment history
     *
     *   status: new → in_production → ready → delivered (or cancelled)
     *
     * All additive; no existing table is altered.
     */
    public function up(): void
    {
        Schema::create('cake_orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number')->unique();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name');
            $table->string('customer_phone', 30)->nullable();
            $table->string('flavour');
            $table->decimal('weight_kg', 8, 2)->default(1);
            $table->text('design_notes')->nullable();
            $table->text('cake_message')->nullable();
            $table->string('reference_photo')->nullable();
            $table->enum('fulfilment', ['pickup', 'delivery'])->default('pickup');
            $table->date('delivery_date');
            $table->time('delivery_time')->nullable();
            $table->string('delivery_address')->nullable();
            $table->enum('status', ['new', 'in_production', 'ready', 'delivered', 'cancelled'])->default('new');
            $table->decimal('total_price', 12, 2)->default(0);
            $table->decimal('advance_paid', 12, 2)->default(0);
            $table->decimal('balance_due', 12, 2)->default(0);
            $table->text('notes')->nullable();
            $table->string('business_type')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('delivery_date');
            $table->index(['status', 'delivery_date']);
        });

        Schema::create('cake_order_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cake_order_id')->constrained('cake_orders')->cascadeOnDelete();
            $table->enum('type', ['advance', 'final', 'refund'])->default('advance');
            $table->decimal('amount', 12, 2);
            $table->string('payment_method', 50)->default('cash');
            $table->timestamp('paid_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('cake_order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cake_order_payments');
        Schema::dropIfExists('cake_orders');
    }
};
