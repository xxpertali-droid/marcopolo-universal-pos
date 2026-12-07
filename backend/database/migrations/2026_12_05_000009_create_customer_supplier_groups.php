<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Customer & supplier segmentation + credit control.
     *
     *  - `customer_groups` (e.g. Wholesale, Retail, VIP) carry a default credit
     *    limit and discount that members inherit.
     *  - `customers` gain a group, an explicit credit limit, accrued loyalty
     *    points and lifetime spend.
     *  - `supplier_groups` (e.g. Distributor, Local) segment suppliers.
     *
     * All additive; existing rows are untouched.
     */
    public function up(): void
    {
        Schema::create('customer_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->decimal('credit_limit', 12, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('supplier_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->after('address')->constrained('customer_groups')->nullOnDelete();
            $table->decimal('credit_limit', 12, 2)->nullable()->after('balance');
            $table->unsignedInteger('loyalty_points')->default(0)->after('credit_limit');
            $table->decimal('total_spent', 14, 2)->default(0)->after('loyalty_points');
            $table->index('group_id');
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->after('address')->constrained('supplier_groups')->nullOnDelete();
            $table->index('group_id');
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropForeign(['group_id']);
            $table->dropIndex(['group_id']);
            $table->dropColumn('group_id');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->dropForeign(['group_id']);
            $table->dropIndex(['group_id']);
            $table->dropColumn(['group_id', 'credit_limit', 'loyalty_points', 'total_spent']);
        });

        Schema::dropIfExists('supplier_groups');
        Schema::dropIfExists('customer_groups');
    }
};
