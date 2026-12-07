<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Wire the new physical register + store-scoping onto existing tables.
     *
     *  - `cash_registers` (the shift) now belongs to a physical `registers` row.
     *  - `products` may be assigned to a single store (`branch_id`), or left
     *    null for a shared / warehouse product.
     *  - `categories` gain a self-referencing parent for subcategories.
     *  - `pos_orders.payment_method` gains the `bank_transfer` option so the
     *    legacy single-method column stays in step with the new payment methods.
     *
     * All changes are additive and leave existing data and defaults intact.
     */
    public function up(): void
    {
        Schema::table('cash_registers', function (Blueprint $table) {
            $table->foreignId('register_id')->nullable()->after('branch_id')->constrained()->nullOnDelete();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->after('category_id')->constrained()->nullOnDelete();
            $table->index('branch_id');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->foreignId('parent_id')->nullable()->after('id')->constrained('categories')->nullOnDelete();
            $table->index('parent_id');
        });

        DB::statement("ALTER TABLE pos_orders MODIFY payment_method ENUM('card', 'cash', 'mobile', 'credit', 'partial', 'bank_transfer') NOT NULL DEFAULT 'card'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE pos_orders MODIFY payment_method ENUM('card', 'cash', 'mobile', 'credit', 'partial') NOT NULL DEFAULT 'card'");

        Schema::table('categories', function (Blueprint $table) {
            $table->dropForeign(['parent_id']);
            $table->dropIndex(['parent_id']);
            $table->dropColumn('parent_id');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
            $table->dropIndex(['branch_id']);
            $table->dropColumn('branch_id');
        });

        Schema::table('cash_registers', function (Blueprint $table) {
            $table->dropForeign(['register_id']);
            $table->dropColumn('register_id');
        });
    }
};
