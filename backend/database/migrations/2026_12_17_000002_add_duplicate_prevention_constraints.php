<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Duplicate-prevention constraints.
 *
 * The duplicate audit found NO existing duplicates or orphans, but several
 * tables lacked the DB-level unique constraints their natural keys warrant.
 * These constraints make duplicate entry impossible even under concurrent
 * requests (the DB enforces them regardless of app-layer validation).
 *
 * All pre-checks confirmed total == distinct, so these add safely.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Suppliers: a phone/email identifies one supplier.
        // Data is clean (88/88 distinct) so these add without dedup.
        Schema::table('suppliers', function (Blueprint $table) {
            $table->unique('phone');
            $table->unique('email');
        });

        // Modifier options: one option name per group.
        Schema::table('modifier_options', function (Blueprint $table) {
            $table->unique(['modifier_group_id', 'name'], 'modifier_options_group_name_unique');
        });

        // Recipe ingredients: one ingredient row per recipe.
        Schema::table('recipe_ingredients', function (Blueprint $table) {
            $table->unique(['recipe_id', 'ingredient_product_id'], 'recipe_ingredients_recipe_ingredient_unique');
        });

        // Product variants: one variant name per product.
        Schema::table('product_variants', function (Blueprint $table) {
            $table->unique(['product_id', 'name'], 'product_variants_product_name_unique');
        });

        // Deals: a deal name is unique per business type.
        Schema::table('deals', function (Blueprint $table) {
            $table->unique(['name', 'business_type'], 'deals_name_business_type_unique');
        });

        // Modifier groups: a group name is unique per business type.
        Schema::table('modifier_groups', function (Blueprint $table) {
            $table->unique(['name', 'business_type'], 'modifier_groups_name_business_type_unique');
        });
    }

    public function down(): void
    {
        Schema::table('modifier_groups', function (Blueprint $table) {
            $table->dropUnique('modifier_groups_name_business_type_unique');
        });
        Schema::table('deals', function (Blueprint $table) {
            $table->dropUnique('deals_name_business_type_unique');
        });
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropUnique('product_variants_product_name_unique');
        });
        Schema::table('recipe_ingredients', function (Blueprint $table) {
            $table->dropUnique('recipe_ingredients_recipe_ingredient_unique');
        });
        Schema::table('modifier_options', function (Blueprint $table) {
            $table->dropUnique('modifier_options_group_name_unique');
        });
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropUnique(['phone']);
            $table->dropUnique(['email']);
        });
    }
};
