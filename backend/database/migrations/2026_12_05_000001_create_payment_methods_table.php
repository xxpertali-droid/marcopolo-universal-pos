<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Payment method lookup. Replaces the hardcoded payment_method enum on
     * pos_orders with a manageable list so cashiers can offer cash, card,
     * bank transfer, mobile wallet, credit etc. and the frontend can render
     * the drawer with whatever the store actually supports.
     *
     * `is_cash` marks methods that settle into the cash drawer (cash) versus
     * those that settle into the bank (card / mobile / transfer) — used by
     * drawer reconciliation and the sales ledger.
     */
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->boolean('is_cash')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_methods');
    }
};
