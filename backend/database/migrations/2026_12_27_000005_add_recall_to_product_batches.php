<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch recall / quarantine support for the pharmacy (and any batch-tracked)
 * vertical. A recalled lot can no longer be sold: the FEFO sale pool excludes
 * recalled batches and a recall removes the lot's remaining units from the
 * product's aggregate stock so it can never be dispensed again.
 *
 * Additive and nullable — existing batches keep NULL and behave exactly as
 * before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('product_batches', 'recalled_at')) {
            return;
        }

        Schema::table('product_batches', function (Blueprint $table) {
            $table->timestamp('recalled_at')->nullable()->after('received_at');
            $table->string('recall_reason')->nullable()->after('recalled_at');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('product_batches', 'recalled_at')) {
            return;
        }

        Schema::table('product_batches', function (Blueprint $table) {
            $table->dropColumn(['recalled_at', 'recall_reason']);
        });
    }
};
