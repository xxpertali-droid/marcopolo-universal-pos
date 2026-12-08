<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Electronics — installment / EMI plans and their payment schedule.
 *
 * A plan finances a product over N months with a down payment, an optional
 * interest %, and an equal monthly installment. A child table carries one row
 * per installment (due date, paid date, pending/paid/overdue status) so the
 * schedule can be aged and reminded. Linking the payment to a POS payment
 * (pos_payment_id) keeps the ledger consistent when settled at the counter.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installment_plans', function (Blueprint $table) {
            $table->id();
            $table->string('plan_number', 40)->unique();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name', 150);
            $table->string('customer_phone', 30)->nullable();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->decimal('total_amount', 12, 2);
            $table->decimal('down_payment', 12, 2)->default(0);
            $table->decimal('financed_amount', 12, 2);
            $table->unsignedInteger('months')->default(3);
            $table->decimal('interest_percent', 5, 2)->default(0);
            $table->decimal('monthly_installment', 12, 2);
            $table->date('start_date');
            $table->date('next_due_date');
            $table->string('status', 20)->default('active'); // active | completed | defaulted | cancelled
            $table->string('business_type', 40)->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status');
            $table->index('next_due_date');
            $table->index('customer_id');
        });

        Schema::create('installment_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('installment_plan_id')->constrained('installment_plans')->cascadeOnDelete();
            $table->unsignedInteger('installment_no');
            $table->decimal('amount', 12, 2);
            $table->date('due_date');
            $table->date('paid_date')->nullable();
            $table->string('status', 20)->default('pending'); // pending | paid | overdue
            $table->string('payment_method', 40)->nullable();
            $table->foreignId('pos_payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index('installment_plan_id');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('installment_payments');
        Schema::dropIfExists('installment_plans');
    }
};
