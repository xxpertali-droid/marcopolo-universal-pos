<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Expand the legacy `pos_orders.payment_method` enum with `room` — a hotel
     * guest's restaurant order charged to their folio (no till cash collected;
     * the hotel collects it at folio settlement). Additive — existing values
     * are preserved, so historical orders are untouched.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE pos_orders MODIFY payment_method ENUM('card', 'cash', 'mobile', 'credit', 'partial', 'bank_transfer', 'easypaisa', 'jazzcash', 'room') NOT NULL DEFAULT 'card'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE pos_orders MODIFY payment_method ENUM('card', 'cash', 'mobile', 'credit', 'partial', 'bank_transfer', 'easypaisa', 'jazzcash') NOT NULL DEFAULT 'card'");
    }
};
