<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Catering payment ledger — advances AND installments.
     *
     * Every advance / installment / final settlement is logged as a row here
     * with a human receipt number. catering_events.advance_paid is a running
     * total kept in sync by the controller (capped at the event total), so the
     * existing /catering-events/{id}/advance endpoint and the event list keep
     * working unchanged. This ledger is the audit trail + receipt source.
     *
     *   catering_payments
     *     id, catering_event_id, amount, method, reference, note,
     *     receipt_no, paid_at, created_by, timestamps
     *
     * Additive.
     */
    public function up(): void
    {
        Schema::create('catering_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catering_event_id')->constrained('catering_events')->cascadeOnDelete();
            $table->decimal('amount', 10, 2);
            $table->string('method', 30)->default('cash');
            $table->string('reference', 100)->nullable();
            $table->string('note', 255)->nullable();
            $table->string('receipt_no', 40)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['catering_event_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catering_payments');
    }
};
