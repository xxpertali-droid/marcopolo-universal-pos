<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Electronics — product warranties.
 *
 * A warranty is attached to a serial-tracked unit (or a product line when no
 * serial exists) and carries a period, a start/end window and a life-cycle
 * status (active → claimed/expired/void). Supports warranty lookup by serial or
 * customer phone and an "expiring soon" report.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warranties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('serial_id')->nullable()->constrained('product_serials')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name', 150);
            $table->string('customer_phone', 30)->nullable();
            $table->unsignedInteger('warranty_period_months')->default(12);
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 20)->default('active'); // active | claimed | expired | void
            $table->string('claim_reason', 500)->nullable();
            $table->string('business_type', 40)->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('product_id');
            $table->index('serial_id');
            $table->index('end_date');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warranties');
    }
};
