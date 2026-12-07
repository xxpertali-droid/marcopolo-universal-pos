<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->decimal('credit_amount', 12, 2)->default(0);
            $table->index('customer_id');
        });

        DB::statement("ALTER TABLE pos_orders MODIFY payment_method ENUM('card', 'cash', 'mobile', 'credit', 'partial') NOT NULL DEFAULT 'card'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE pos_orders MODIFY payment_method ENUM('card', 'cash', 'mobile') NOT NULL DEFAULT 'card'");

        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropIndex(['customer_id']);
            $table->dropConstrainedForeignId('customer_id');
            $table->dropColumn(['paid_amount', 'credit_amount']);
        });
    }
};
