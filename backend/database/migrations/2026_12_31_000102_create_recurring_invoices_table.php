<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring invoices for the GENERAL business vertical.
 *
 * A recurring invoice defines a billing schedule (daily / weekly / monthly /
 * quarterly / yearly) for a customer. While active, the `recurring:run`
 * scheduler generates a real POS order (invoice) for every due schedule and
 * advances next_run_date — so a subscription/retainer bills itself without
 * manual re-entry. Generation posts to the GL and the customer ledger, so the
 * invoice workflow and outstanding balances stay intact.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recurring_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number')->unique();
            $table->string('business_type')->nullable()->index();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('title');
            // daily | weekly | monthly | quarterly | yearly
            $table->string('schedule')->default('monthly');
            $table->unsignedInteger('interval')->default(1);
            $table->unsignedTinyInteger('day_of_month')->nullable();
            $table->date('start_date');
            $table->date('next_run_date');
            $table->date('end_date')->nullable();
            $table->json('items');
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('tax', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            // How each generated invoice is settled: cash | card | mobile | credit.
            $table->string('payment_method')->default('credit');
            // active | paused | cancelled
            $table->string('status')->default('active');
            $table->boolean('auto_generate')->default(true);
            $table->timestamp('last_generated_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_run_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_invoices');
    }
};
