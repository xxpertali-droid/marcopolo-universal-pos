<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Composite indexes for the dominant business-scoped query patterns.
 *
 * Every catalog/order query is scoped to the ACTIVE business type
 * (business_type = ? OR business_type IS NULL) and usually filtered and ordered
 * by the same columns. Separate single-column indexes let MySQL filter on one
 * column but filesort or re-scan for the others; a composite index lets it walk
 * the tree in the exact order the query needs. Additive and reversible — no
 * schema/data change, only faster reads as the tables grow.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Product list: scoped to a business, ordered by name (default index).
        Schema::table('products', function (Blueprint $table) {
            $table->index(['business_type', 'name'], 'products_business_type_name_index');
            // POS/catalog active filter within a business.
            $table->index(['business_type', 'is_active'], 'products_business_type_is_active_index');
        });

        // Dashboard / reports: business + status + date-range aggregation.
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->index(['business_type', 'status', 'created_at'], 'pos_orders_business_type_status_created_index');
        });

        // Category list: scoped to a business, ordered by name.
        Schema::table('categories', function (Blueprint $table) {
            $table->index(['business_type', 'name'], 'categories_business_type_name_index');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_business_type_name_index');
            $table->dropIndex('products_business_type_is_active_index');
        });

        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropIndex('pos_orders_business_type_status_created_index');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->dropIndex('categories_business_type_name_index');
        });
    }
};
