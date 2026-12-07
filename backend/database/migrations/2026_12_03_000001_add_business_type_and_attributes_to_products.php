<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Server-side business-type isolation + business-specific product attributes.
     *
     * `business_type` is NULL for legacy records (created before tagging), which
     * the API intentionally treats as belonging to every business so existing
     * data is never silently hidden. New records are tagged with the active
     * vertical by the frontend and validated by the API.
     */
    public function up(): void
    {
        // Products: the vertical a product belongs to + vertical-specific fields.
        Schema::table('products', function (Blueprint $table) {
            $table->string('business_type')->nullable()->after('category_id')->index();
            $table->decimal('wholesale_price', 10, 2)->nullable()->after('selling_price');
            $table->unsignedInteger('min_order_qty')->default(0)->after('wholesale_price');
            $table->boolean('is_weighable')->default(false)->after('min_order_qty');
            $table->decimal('weight_value', 10, 3)->nullable()->after('is_weighable');
            $table->boolean('perishable')->default(false)->after('weight_value');
            $table->string('generic_name')->nullable()->after('perishable');
            $table->string('dosage_strength')->nullable()->after('generic_name');
            $table->decimal('discount_percent', 5, 2)->nullable()->after('dosage_strength');
            $table->unsignedInteger('loyalty_points')->default(0)->after('discount_percent');
        });

        // Categories: the vertical a category belongs to.
        Schema::table('categories', function (Blueprint $table) {
            $table->string('business_type')->nullable()->after('name')->index();
        });

        // Units of measurement: each vertical can keep its own unit set.
        Schema::table('units', function (Blueprint $table) {
            $table->string('business_type')->nullable()->after('name')->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['business_type']);
            $table->dropColumn([
                'business_type', 'wholesale_price', 'min_order_qty', 'is_weighable',
                'weight_value', 'perishable', 'generic_name', 'dosage_strength',
                'discount_percent', 'loyalty_points',
            ]);
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->dropIndex(['business_type']);
            $table->dropColumn('business_type');
        });

        Schema::table('units', function (Blueprint $table) {
            $table->dropIndex(['business_type']);
            $table->dropColumn('business_type');
        });
    }
};
