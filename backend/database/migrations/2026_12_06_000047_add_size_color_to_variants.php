<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Structured size × colour matrix fields on variants (garments).
     *
     * A variant already carries a display `name` ("Red / M"); these columns hold
     * the structured attributes so the matrix grid and the size/colour reports
     * can filter and group without parsing the name. Additive — existing
     * variants keep their name and get null size/colour.
     */
    public function up(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->string('size', 20)->nullable()->after('name');
            $table->string('color', 40)->nullable()->after('size');
            $table->index(['product_id', 'size', 'color']);
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropIndex(['product_id', 'size', 'color']);
            $table->dropColumn(['size', 'color']);
        });
    }
};
