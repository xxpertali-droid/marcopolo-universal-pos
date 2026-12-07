<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Per-branch inventory: how much of each product is allocated to a branch.
        Schema::create('branch_stock', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->integer('quantity')->default(0);
            $table->timestamps();

            $table->unique(['branch_id', 'product_id']);
            $table->index('product_id');
        });

        // Stock transfer history. A null from_branch_id means "from the warehouse /
        // head-office pool" (i.e. drawn out of the global product stock).
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('from_branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->unsignedBigInteger('to_branch_id')->nullable();
            $table->integer('quantity');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->foreign('to_branch_id')->references('id')->on('branches')->nullOnDelete();
            $table->index('to_branch_id');
            $table->index('created_at');
        });

        // Add real FK constraints to the branch_id columns that were added
        // as bare unsignedBigInteger columns in the branches migration.
        Schema::table('users', function (Blueprint $table) {
            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
        });
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
        });
        Schema::table('cash_registers', function (Blueprint $table) {
            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
        });

        // Stock-adjustment history now also records stock transfers.
        DB::statement("ALTER TABLE stock_adjustments MODIFY COLUMN type ENUM('initial','sale','adjustment','restock','refund','purchase','transfer') NOT NULL DEFAULT 'adjustment'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE stock_adjustments MODIFY COLUMN type ENUM('initial','sale','adjustment','restock','refund','purchase') NOT NULL DEFAULT 'adjustment'");

        Schema::table('cash_registers', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
        });
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
        });

        Schema::dropIfExists('stock_transfers');
        Schema::dropIfExists('branch_stock');
    }
};
