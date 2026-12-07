<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Seasonal sales / promotions, auto-applied at billing for the active
     * business type.
     *
     *   type            how the discount is scoped: `category` or `product`
     *   target_id       the category_id (type=category) or product_id (type=product)
     *   discount_type   `percent` (of the item price) or `fixed` (amount off per unit)
     *   discount_value  the percent (e.g. 15) or fixed amount
     *   start_date      promotion active from this date (inclusive)
     *   end_date        promotion active until this date (inclusive)
     *   business_type   which vertical owns the promotion (isolation)
     *   is_active       manual on/off switch
     *
     * Additive: existing sales are untouched; only new bills pick promotions up.
     */
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('business_type')->index();
            $table->enum('type', ['category', 'product'])->default('product');
            $table->unsignedBigInteger('target_id');            // category_id or product_id
            $table->enum('discount_type', ['percent', 'fixed'])->default('percent');
            $table->decimal('discount_value', 10, 2);
            $table->date('start_date');
            $table->date('end_date');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['business_type', 'is_active', 'start_date', 'end_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotions');
    }
};
