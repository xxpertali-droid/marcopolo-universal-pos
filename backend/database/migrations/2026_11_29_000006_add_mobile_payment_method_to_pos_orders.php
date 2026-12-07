<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Extend the POS order payment methods to match the frontend UI.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE pos_orders MODIFY payment_method ENUM('card', 'cash', 'mobile') NOT NULL DEFAULT 'card'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE pos_orders MODIFY payment_method ENUM('card', 'cash') NOT NULL DEFAULT 'card'");
    }
};
