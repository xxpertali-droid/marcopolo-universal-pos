<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE stock_adjustments MODIFY COLUMN type ENUM('initial','sale','adjustment','restock','refund','purchase','transfer','production') NOT NULL DEFAULT 'adjustment'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE stock_adjustments MODIFY COLUMN type ENUM('initial','sale','adjustment','restock','refund','purchase','transfer') NOT NULL DEFAULT 'adjustment'");
    }
};
