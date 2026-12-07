<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Deals & combos (restaurant).
     *
     * A deal bundles several menu items at a single promotional price (e.g. a
     * "Family Combo" that includes a pizza + 2 drinks + a side). The items and
     * the bundled price are stored on the deal; a deal may be time-boxed
     * (valid_from / valid_to).
     *
     *   deals      the bundle definition (name, one price, validity window)
     *   deal_items the items that make up the bundle (product + qty)
     *   pos_order_deals a record of a deal sold on an order (a snapshot of the
     *                   name + price so history stays correct if the deal
     *                   changes later)
     */
    public function up(): void
    {
        Schema::create('deals', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('price', 12, 2);
            $table->string('business_type')->nullable()->index();
            $table->boolean('is_active')->default(true);
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->string('image')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('deal_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deal_id')->constrained('deals')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->decimal('quantity', 10, 3)->default(1);
            $table->timestamps();

            $table->unique(['deal_id', 'product_id']);
        });

        Schema::create('pos_order_deals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pos_order_id')->constrained('pos_orders')->cascadeOnDelete();
            $table->foreignId('deal_id')->nullable()->constrained('deals')->nullOnDelete();
            $table->string('name');
            $table->decimal('price', 12, 2);
            $table->decimal('quantity', 10, 3)->default(1);
            $table->timestamps();

            $table->index('pos_order_id');
        });

        // The total of the deals sold on an order, added on top of the items'
        // subtotal so a bundled price flows into the order total and ledger.
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->decimal('deal_charge', 12, 2)->default(0)->after('delivery_charge');
        });
    }

    public function down(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropColumn('deal_charge');
        });

        Schema::dropIfExists('pos_order_deals');
        Schema::dropIfExists('deal_items');
        Schema::dropIfExists('deals');
    }
};
