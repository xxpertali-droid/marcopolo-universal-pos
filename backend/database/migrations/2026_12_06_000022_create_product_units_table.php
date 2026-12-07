<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-product selling units with a conversion to the product's BASE unit and
     * an optional price for that unit (e.g. a product sold by piece (base) can
     * also be sold by dozen @ 12x, carton @ 24x, or by kg/gram when weighable).
     *
     *   product_id         the product this unit belongs to
     *   unit_id            the Unit (kg, gram, dozen, carton, piece, …)
     *   conversion_factor  how many BASE units one of this unit equals (dozen = 12)
     *   price              selling price per THIS unit (null → derive from base price × factor)
     *   is_default         the unit the POS shows first
     *
     * Additive: products without rows keep their single unit_id behaviour.
     */
    public function up(): void
    {
        Schema::create('product_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('unit_id')->constrained()->cascadeOnDelete();
            $table->decimal('conversion_factor', 12, 3)->default(1);
            $table->decimal('price', 12, 2)->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->unique(['product_id', 'unit_id']);
            $table->index('product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_units');
    }
};
