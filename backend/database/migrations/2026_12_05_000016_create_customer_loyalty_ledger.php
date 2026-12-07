<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Loyalty points ledger + sale redemption tracking.
     *
     * - `customer_loyalty_ledger` — every point change (earned on a sale,
     *   redeemed at checkout) with a running balance, so the points balance is
     *   auditable and reversible.
     * - `pos_orders.loyalty_points_used` / `pos_orders.loyalty_discount` — what a
     *   sale redeemed and the discount value applied (1 point = 1 currency unit).
     *   `discount_amount` stays the manual cashier discount; the total subtracts
     *   BOTH so the ledger balances.
     */
    public function up(): void
    {
        Schema::create('customer_loyalty_ledger', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->integer('points'); // signed: +earned / -redeemed
            $table->integer('balance_after')->default(0);
            $table->enum('type', ['earned', 'redeemed'])->default('earned');
            $table->string('reference')->nullable();
            $table->string('description')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('customer_id');
            $table->index('type');
        });

        Schema::table('pos_orders', function (Blueprint $table) {
            $table->unsignedInteger('loyalty_points_used')->default(0)->after('discount_amount');
            $table->decimal('loyalty_discount', 12, 2)->default(0)->after('loyalty_points_used');
        });
    }

    public function down(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropColumn(['loyalty_points_used', 'loyalty_discount']);
        });
        Schema::dropIfExists('customer_loyalty_ledger');
    }
};
