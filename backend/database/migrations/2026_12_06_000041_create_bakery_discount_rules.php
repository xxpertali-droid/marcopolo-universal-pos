<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Same-day expiry / end-of-day discount rules (bakery).
     *
     * A rule discounts fresh products after a time of day (e.g. 20% after 6 PM)
     * so leftover stock sells before close. A rule applies to one product or, when
     * `product_id` is null, to every bakery product. `is_auto` marks whether the
     * POS applies it automatically; manual mode leaves the discount to the cashier.
     *
     *   bakery_discount_rules  product | all-products, percent, from-time, auto
     *
     * All additive.
     */
    public function up(): void
    {
        Schema::create('bakery_discount_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->nullable()->constrained('products')->cascadeOnDelete();
            $table->decimal('discount_percent', 5, 2);
            $table->time('applies_after_time');
            $table->time('applies_until_time')->nullable();
            $table->boolean('is_auto')->default(true);
            $table->boolean('is_active')->default(true);
            $table->string('business_type')->nullable()->index();
            $table->timestamps();

            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bakery_discount_rules');
    }
};
