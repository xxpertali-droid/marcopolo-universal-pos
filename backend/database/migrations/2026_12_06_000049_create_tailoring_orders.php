<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tailoring / alteration orders (garments, optional module).
     *
     * A tailoring order captures the customer's measurements (a JSON map, e.g.
     * {chest, waist, length, sleeve}), the garment being altered, a delivery
     * date and the charges with an advance / balance, so the workshop can track
     * the job from received → delivered.
     *
     *   tailoring_orders
     *     id, order_number, customer_id, customer_name, customer_phone,
     *     product_id (nullable), description, measurements (json),
     *     delivery_date, status, charges, advance_paid, balance_due,
     *     notes, business_type, created_by
     *
     * Additive.
     */
    public function up(): void
    {
        Schema::create('tailoring_orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number')->unique();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name');
            $table->string('customer_phone', 30)->nullable();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('description')->nullable();
            $table->json('measurements')->nullable();
            $table->date('delivery_date')->nullable();
            $table->enum('status', ['received', 'measuring', 'in_progress', 'ready', 'delivered', 'cancelled'])->default('received');
            $table->decimal('charges', 12, 2)->default(0);
            $table->decimal('advance_paid', 12, 2)->default(0);
            $table->decimal('balance_due', 12, 2)->default(0);
            $table->text('notes')->nullable();
            $table->string('business_type')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status');
            $table->index('delivery_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tailoring_orders');
    }
};
