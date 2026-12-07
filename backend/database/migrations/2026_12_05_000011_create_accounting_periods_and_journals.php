<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Accounting periods + grouped journal entries.
     *
     *  - `fiscal_periods` — open/closed accounting periods for reporting.
     *  - `journal_entries` — a balanced double-entry header (debits == credits).
     *  - `journal_entry_lines` — the debit/credit lines, each against one account.
     *  - `account_transactions.journal_entry_id` — links GL rows to their journal
     *    so the general ledger can be traced back to the entry that posted it.
     *
     * All additive; existing GL rows keep working.
     */
    public function up(): void
    {
        Schema::create('fiscal_periods', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->date('start_date');
            $table->date('end_date');
            $table->enum('status', ['open', 'closed'])->default('open');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        Schema::create('journal_entries', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->string('reference')->nullable();
            $table->string('description')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->enum('status', ['posted', 'void'])->default('posted');
            $table->timestamps();

            $table->index('date');
        });

        Schema::create('journal_entry_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('journal_entry_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->decimal('debit', 12, 2)->default(0);
            $table->decimal('credit', 12, 2)->default(0);
            $table->timestamps();

            $table->index('journal_entry_id');
            $table->index('account_id');
        });

        Schema::table('account_transactions', function (Blueprint $table) {
            $table->foreignId('journal_entry_id')->nullable()->after('transfer_id')->constrained()->nullOnDelete();
            $table->index('journal_entry_id');
        });
    }

    public function down(): void
    {
        Schema::table('account_transactions', function (Blueprint $table) {
            $table->dropForeign(['journal_entry_id']);
            $table->dropIndex(['journal_entry_id']);
            $table->dropColumn('journal_entry_id');
        });

        Schema::dropIfExists('journal_entry_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('fiscal_periods');
    }
};
