<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Electronics — repair job cards.
 *
 * A repair job records a customer device brought in for service: the device
 * (brand/model, optional serial/IMEI link), the reported issue, a status
 * workflow (received → diagnosed → in_progress → ready → delivered / cancelled),
 * parts + labour costing, advance/balance and a delivery date. Parts are tracked
 * on a child table so each line carries its own quantity/price.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repair_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('job_number', 40)->unique();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name', 150);
            $table->string('customer_phone', 30)->nullable();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('serial_id')->nullable()->constrained('product_serials')->nullOnDelete();
            $table->string('device_brand', 80)->nullable();
            $table->string('device_model', 120)->nullable();
            $table->text('issue_description');
            $table->string('status', 20)->default('received'); // received | diagnosed | in_progress | ready | delivered | cancelled
            $table->string('technician', 100)->nullable();
            $table->text('diagnosis_notes')->nullable();
            $table->decimal('parts_cost', 12, 2)->default(0);
            $table->decimal('labour_charges', 12, 2)->default(0);
            $table->decimal('estimated_cost', 12, 2)->nullable();
            $table->decimal('advance_paid', 12, 2)->default(0);
            $table->decimal('balance_due', 12, 2)->default(0);
            $table->date('delivery_date')->nullable();
            $table->string('business_type', 40)->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status');
            $table->index('customer_id');
            $table->index('created_at');
        });

        Schema::create('repair_job_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('repair_job_id')->constrained('repair_jobs')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('part_name', 150);
            $table->decimal('quantity', 10, 2)->default(1);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->timestamps();

            $table->index('repair_job_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repair_job_parts');
        Schema::dropIfExists('repair_jobs');
    }
};
