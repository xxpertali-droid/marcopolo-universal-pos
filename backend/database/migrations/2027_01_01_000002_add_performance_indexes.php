<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive performance indexes for the hot read paths (POS lookup, checkout
 * FEFO pool, dashboard/expense queries, customer listing).
 *
 * Purely additive: no column/table renames and no data changes. Every index is
 * guarded with Schema::hasIndex() so re-running on a DB where an index already
 * exists (or where another migration added the same index) is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Variant barcode / SKU lookup (POS scan fallback when the code is not
        // a product-level barcode): previously a full product_variants scan.
        Schema::table('product_variants', function (Blueprint $table) {
            if (! Schema::hasIndex('product_variants', ['barcode'])) {
                $table->index('barcode', 'product_variants_barcode_index');
            }
            if (! Schema::hasIndex('product_variants', ['sku'])) {
                $table->index('sku', 'product_variants_sku_index');
            }
        });

        // Expiry-driven reads: FEFO pool ordering on checkout and
        // "batches expiring soon" dashboard counters.
        Schema::table('product_batches', function (Blueprint $table) {
            if (! Schema::hasIndex('product_batches', ['expiry_date'])) {
                $table->index('expiry_date', 'product_batches_expiry_date_index');
            }
        });

        // Dashboard "expenses today" and P&L date ranges are always scoped by
        // business_type AND expense_date — a composite index serves both.
        Schema::table('expenses', function (Blueprint $table) {
            if (! Schema::hasIndex('expenses', ['business_type', 'expense_date'])) {
                $table->index(['business_type', 'expense_date'], 'expenses_business_type_expense_date_index');
            }
        });

        // Dashboard "reservations today" filters business_type + reserved_at.
        Schema::table('restaurant_reservations', function (Blueprint $table) {
            if (! Schema::hasIndex('restaurant_reservations', ['business_type', 'reserved_at'])) {
                $table->index(['business_type', 'reserved_at'], 'restaurant_reservations_business_type_reserved_at_index');
            }
        });

        // Customer list: business-scoped, ordered by name.
        Schema::table('customers', function (Blueprint $table) {
            if (! Schema::hasIndex('customers', ['business_type', 'name'])) {
                $table->index(['business_type', 'name'], 'customers_business_type_name_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            if (Schema::hasIndex('product_variants', ['barcode'])) {
                $table->dropIndex('product_variants_barcode_index');
            }
            if (Schema::hasIndex('product_variants', ['sku'])) {
                $table->dropIndex('product_variants_sku_index');
            }
        });
        Schema::table('product_batches', function (Blueprint $table) {
            if (Schema::hasIndex('product_batches', ['expiry_date'])) {
                $table->dropIndex('product_batches_expiry_date_index');
            }
        });
        Schema::table('expenses', function (Blueprint $table) {
            if (Schema::hasIndex('expenses', ['business_type', 'expense_date'])) {
                $table->dropIndex('expenses_business_type_expense_date_index');
            }
        });
        Schema::table('restaurant_reservations', function (Blueprint $table) {
            if (Schema::hasIndex('restaurant_reservations', ['business_type', 'reserved_at'])) {
                $table->dropIndex('restaurant_reservations_business_type_reserved_at_index');
            }
        });
        Schema::table('customers', function (Blueprint $table) {
            if (Schema::hasIndex('customers', ['business_type', 'name'])) {
                $table->dropIndex('customers_business_type_name_index');
            }
        });
    }
};
