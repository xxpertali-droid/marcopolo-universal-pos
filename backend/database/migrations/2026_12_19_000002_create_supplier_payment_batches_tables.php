<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bulk supplier payment batches + per-supplier payment lines.
 *
 *  - `supplier_payment_batches` — one row per bulk payment submission (a batch
 *    of payments processed together). Carries the batch reference (the unique
 *    "bulk payment batch ID"), the tender method/account used, the overall
 *    status, and an idempotency key so a retried submission cannot double-post.
 *  - `supplier_payment_batch_items` — one row per supplier in the batch, with
 *    its own transaction reference and the amount actually paid. Ledger entries
 *    and GL postings hang off the item, so each supplier gets its own receipt
 *    and the batch can be reconciled item-by-item.
 *
 * All additive; existing tables are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_payment_batches', function (Blueprint $table) {
            $table->id();
            $table->string('batch_reference')->unique();
            $table->string('idempotency_key')->nullable()->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('payment_method'); // cash | bank_transfer | jazzcash | easypaisa
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->enum('status', ['completed', 'partial', 'failed'])->default('completed');
            $table->date('payment_date');
            $table->string('reference_number')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('supplier_count')->default(0);
            $table->timestamps();

            $table->index('payment_date');
            $table->index('status');
        });

        Schema::create('supplier_payment_batch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('supplier_payment_batches')->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->string('transaction_reference')->nullable()->unique();
            $table->decimal('outstanding_before', 12, 2)->default(0);
            $table->decimal('amount_paid', 12, 2);
            $table->decimal('remaining_after', 12, 2)->default(0);
            $table->enum('status', ['completed', 'partial', 'failed'])->default('completed');
            $table->foreignId('ledger_entry_id')->nullable()->constrained('supplier_ledger_entries')->nullOnDelete();
            $table->timestamps();

            $table->index('supplier_id');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_payment_batch_items');
        Schema::dropIfExists('supplier_payment_batches');
    }
};
