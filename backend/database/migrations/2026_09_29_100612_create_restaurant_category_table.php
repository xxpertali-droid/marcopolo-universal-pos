<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('restaurant_category', function (Blueprint $table) {
            $table->foreignId('restaurant_id')->constrained()->onDelete('cascade');
            $table->foreignId('restaurant_category_id')->constrained('restaurant_categories')->onDelete('cascade');
            $table->timestamps();

            $table->primary(['restaurant_id', 'restaurant_category_id']);
            $table->index('restaurant_id');
            $table->index('restaurant_category_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('restaurant_category');
    }
};
