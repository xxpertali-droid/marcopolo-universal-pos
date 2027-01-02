<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Service orders for the GENERAL business vertical.
 *
 * A service order tracks a billable service job (fixed-price, hourly or
 * recurring). It carries its own line items so a job can bill a service
 * alongside parts/consumables, and converts to a real POS order (invoice) on
 * completion without ever deducting physical inventory for the service lines
 * (services are non-inventory by design).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number')->unique();
            $table->string('business_type')->nullable()->index();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('service_product_id')->nullable();
            $table->string('title');
            $table->text('description')->nullable();
            // fixed | hourly | recurring (how the order is billed).
            $table->string('service_type')->default('fixed');
            $table->decimal('rate', 12, 2)->default(0);
            $table->decimal('hours', 8, 2)->nullable();
            $table->decimal('quantity', 12, 2)->default(1);
            // JSON line items (service lines + parts), like quotations.
            $table->json('items')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('technician')->nullable();
            $table->string('priority')->default('normal');
            // open | in_progress | completed | cancelled | invoiced
            $table->string('status')->default('open');
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('tax', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->unsignedBigInteger('invoiced_order_id')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['status', 'scheduled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_orders');
    }
};
