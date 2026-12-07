<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Expand the legacy `pos_orders.payment_method` enum with the Pakistan
     * mobile-wallet tenders (Easypaisa / JazzCash). Additive — existing values
     * are preserved, so historical orders are untouched.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE pos_orders MODIFY payment_method ENUM('card', 'cash', 'mobile', 'credit', 'partial', 'bank_transfer', 'easypaisa', 'jazzcash') NOT NULL DEFAULT 'card'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE pos_orders MODIFY payment_method ENUM('card', 'cash', 'mobile', 'credit', 'partial', 'bank_transfer') NOT NULL DEFAULT 'card'");
    }
};
