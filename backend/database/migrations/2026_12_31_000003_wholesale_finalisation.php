<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wholesale finalisation — closes the remaining production-hardening gaps:
 *
 *  - customer portal password accounts (portal_password hash + last login)
 *  - commission GL posting marker (posted_at / posted_reference)
 *  - weighted-average product cost (products.avg_cost)
 *  - stock reservation on branch allocations (branch_stock.reserved_quantity)
 *
 * Additive only; every new column is nullable or defaulted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            if (! Schema::hasColumn('customers', 'portal_password')) {
                $table->string('portal_password')->nullable()->after('portal_token');
            }
            if (! Schema::hasColumn('customers', 'portal_last_login_at')) {
                $table->timestamp('portal_last_login_at')->nullable()->after('portal_password');
            }
        });

        Schema::table('distributor_commissions', function (Blueprint $table) {
            if (! Schema::hasColumn('distributor_commissions', 'posted_at')) {
                $table->timestamp('posted_at')->nullable()->after('status');
            }
            if (! Schema::hasColumn('distributor_commissions', 'posted_reference')) {
                $table->string('posted_reference', 80)->nullable()->after('posted_at');
            }
        });

        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'avg_cost')) {
                $table->decimal('avg_cost', 12, 4)->nullable()->after('purchase_price');
            }
        });

        Schema::table('branch_stock', function (Blueprint $table) {
            if (! Schema::hasColumn('branch_stock', 'reserved_quantity')) {
                $table->decimal('reserved_quantity', 12, 3)->default(0)->after('quantity');
            }
        });
    }

    public function down(): void
    {
        Schema::table('branch_stock', function (Blueprint $table) {
            if (Schema::hasColumn('branch_stock', 'reserved_quantity')) {
                $table->dropColumn('reserved_quantity');
            }
        });
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'avg_cost')) {
                $table->dropColumn('avg_cost');
            }
        });
        Schema::table('distributor_commissions', function (Blueprint $table) {
            foreach (['posted_at', 'posted_reference'] as $col) {
                if (Schema::hasColumn('distributor_commissions', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
        Schema::table('customers', function (Blueprint $table) {
            foreach (['portal_password', 'portal_last_login_at'] as $col) {
                if (Schema::hasColumn('customers', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
