<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Garments / clothing vertical expansion.
 *
 * Additive only: every new table is business-type scoped, and products /
 * tailoring_orders gain nullable columns only (existing rows keep working).
 * No column is dropped or renamed.
 *
 *   garment_sizes                 size master (S, M, L, 32, 34 …)
 *   garment_colors                colour master (name, hex, family)
 *   garment_fabrics               fabric master (composition, unit, cost, supplier)
 *   garment_styles                style master (shirt, kurta, trouser …)
 *   garment_collections           collection master (season, year, launch)
 *   garment_size_charts           size chart (measurement rows per size)
 *   customer_measurement_profiles saved customer measurement profiles
 *   garment_alterations           alteration jobs + history
 *   garment_custom_orders         custom garment orders
 *   garment_order_payments        advance / remaining payment ledger
 *   garment_seasonal_prices       seasonal pricing rules
 *   garment_markdowns             markdown rules (product/category/season/collection/variant)
 *   garment_lookbooks             lookbooks
 *   garment_lookbook_items        lookbook products
 *   garment_outfit_bundles        outfit bundles
 *   garment_bundle_items          bundle lines
 *   garment_loyalty_tiers         loyalty tiers (spend threshold → multiplier / discount)
 *   garment_fabric_stocks         fabric roll inventory
 *   garment_fabric_movements      fabric stock ledger (purchase / issue / return / adjust)
 *   garment_production_orders     garment production orders
 *   garment_production_items      production lines (variant, qty, stage)
 *   garment_purchase_plans        purchase plans
 *   garment_purchase_plan_items   purchase plan lines
 *   garment_store_transfers       inter-branch store transfers
 *   garment_transfer_items        transfer lines (variant qty)
 *   garment_commission_rules      commission rules per staff / category
 *   garment_commission_records    commission earned per sale line
 *   garment_consignment_stocks    consignment stock (consignor owned)
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---- Masters ---------------------------------------------------------
        Schema::create('garment_sizes', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('name', 40);
            $table->string('code', 40)->nullable();
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['business_type', 'name']);
        });

        Schema::create('garment_colors', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('name', 60);
            $table->string('code', 40)->nullable();
            $table->string('hex', 12)->nullable();
            $table->string('family', 40)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['business_type', 'name']);
        });

        Schema::create('garment_fabrics', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('name', 120);
            $table->string('code', 40)->nullable();
            $table->string('composition', 120)->nullable();
            $table->string('unit', 20)->default('meter');
            $table->decimal('cost_per_unit', 12, 2)->default(0);
            $table->string('color', 60)->nullable();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['business_type', 'name']);
        });

        Schema::create('garment_styles', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('name', 120);
            $table->string('code', 40)->nullable();
            $table->string('description', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('garment_collections', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('name', 120);
            $table->string('season', 40)->nullable();
            $table->integer('year')->nullable();
            $table->date('launch_date')->nullable();
            $table->date('end_date')->nullable();
            $table->enum('status', ['planned', 'active', 'archived'])->default('planned');
            $table->string('description', 500)->nullable();
            $table->timestamps();
            $table->index(['business_type', 'status']);
        });

        Schema::create('garment_size_charts', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('name', 120);
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->foreignId('collection_id')->nullable()->constrained('garment_collections')->nullOnDelete();
            $table->string('unit', 10)->default('inch');
            $table->json('rows')->nullable(); // [{size, chest, waist, length, ...}]
            $table->string('notes', 500)->nullable();
            $table->timestamps();
        });

        // ---- Tailoring -------------------------------------------------------
        Schema::create('customer_measurement_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name', 150)->nullable();
            $table->string('profile_name', 120)->default('Default');
            $table->json('measurements')->nullable();
            $table->boolean('is_default')->default(false);
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['business_type', 'customer_id']);
        });

        Schema::create('garment_alterations', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('order_number', 40)->unique();
            $table->foreignId('tailoring_order_id')->nullable()->constrained('tailoring_orders')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name', 150);
            $table->string('garment_description', 500)->nullable();
            $table->string('alteration_type', 80)->nullable(); // hem, sleeve, waist, length …
            $table->decimal('charges', 12, 2)->default(0);
            $table->enum('status', ['received', 'in_progress', 'ready', 'delivered', 'cancelled'])->default('received');
            $table->date('due_date')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['business_type', 'status']);
        });

        Schema::create('garment_custom_orders', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('order_number', 40)->unique();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name', 150);
            $table->string('customer_phone', 30)->nullable();
            $table->foreignId('style_id')->nullable()->constrained('garment_styles')->nullOnDelete();
            $table->foreignId('fabric_id')->nullable()->constrained('garment_fabrics')->nullOnDelete();
            $table->foreignId('measurement_profile_id')->nullable()->constrained('customer_measurement_profiles')->nullOnDelete();
            $table->json('measurements')->nullable();
            $table->text('design_instructions')->nullable();
            $table->integer('quantity')->default(1);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->decimal('advance_paid', 12, 2)->default(0);
            $table->decimal('balance_due', 12, 2)->default(0);
            $table->date('delivery_date')->nullable();
            $table->enum('status', ['received', 'measuring', 'in_progress', 'ready', 'delivered', 'cancelled'])->default('received');
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['business_type', 'status']);
        });

        Schema::create('garment_order_payments', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->enum('order_type', ['tailoring', 'custom', 'alteration'])->default('tailoring');
            $table->unsignedBigInteger('order_id')->index();
            $table->decimal('amount', 12, 2);
            $table->string('method', 30)->default('cash');
            $table->timestamp('paid_at')->nullable();
            $table->string('notes', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // ---- Pricing ---------------------------------------------------------
        Schema::create('garment_seasonal_prices', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('name', 120);
            $table->string('season', 40)->nullable();
            $table->foreignId('collection_id')->nullable()->constrained('garment_collections')->nullOnDelete();
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->enum('status', ['draft', 'active', 'ended'])->default('draft');
            $table->timestamps();
            $table->index(['business_type', 'status']);
        });

        Schema::create('garment_markdowns', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('name', 120);
            $table->enum('scope', ['product', 'category', 'season', 'collection', 'variant', 'clearance'])->default('product');
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('season', 40)->nullable();
            $table->foreignId('collection_id')->nullable()->constrained('garment_collections')->nullOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->enum('status', ['draft', 'active', 'ended'])->default('draft');
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->index(['business_type', 'status']);
        });

        // ---- Merchandising ---------------------------------------------------
        Schema::create('garment_lookbooks', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('name', 120);
            $table->string('season', 40)->nullable();
            $table->foreignId('collection_id')->nullable()->constrained('garment_collections')->nullOnDelete();
            $table->string('description', 500)->nullable();
            $table->string('cover_image', 500)->nullable();
            $table->enum('status', ['draft', 'published', 'archived'])->default('draft');
            $table->timestamps();
        });

        Schema::create('garment_lookbook_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lookbook_id')->constrained('garment_lookbooks')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->string('notes', 255)->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->index(['lookbook_id', 'product_id']);
        });

        Schema::create('garment_outfit_bundles', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('name', 120);
            $table->string('sku', 60)->nullable();
            $table->decimal('price', 12, 2)->default(0);
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('garment_bundle_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bundle_id')->constrained('garment_outfit_bundles')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->integer('quantity')->default(1);
            $table->timestamps();
        });

        Schema::create('garment_loyalty_tiers', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('name', 80);
            $table->decimal('min_spend', 12, 2)->default(0);
            $table->decimal('points_multiplier', 5, 2)->default(1);
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // ---- Supply chain ----------------------------------------------------
        Schema::create('garment_fabric_stocks', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->foreignId('fabric_id')->constrained('garment_fabrics')->cascadeOnDelete();
            $table->string('roll_number', 60)->nullable();
            $table->decimal('quantity', 12, 3)->default(0);
            $table->string('unit', 20)->default('meter');
            $table->decimal('cost_per_unit', 12, 2)->default(0);
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->enum('status', ['in_stock', 'reserved', 'consumed'])->default('in_stock');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['business_type', 'fabric_id']);
        });

        Schema::create('garment_fabric_movements', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->foreignId('fabric_stock_id')->constrained('garment_fabric_stocks')->cascadeOnDelete();
            $table->enum('type', ['purchase', 'issue', 'return', 'adjustment'])->default('purchase');
            $table->decimal('quantity', 12, 3)->default(0);
            $table->string('reference', 80)->nullable();
            $table->string('notes', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('garment_production_orders', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('order_number', 40)->unique();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('collection_id')->nullable()->constrained('garment_collections')->nullOnDelete();
            $table->foreignId('fabric_id')->nullable()->constrained('garment_fabrics')->nullOnDelete();
            $table->foreignId('style_id')->nullable()->constrained('garment_styles')->nullOnDelete();
            $table->integer('quantity_planned')->default(0);
            $table->integer('quantity_completed')->default(0);
            $table->date('start_date')->nullable();
            $table->date('due_date')->nullable();
            $table->enum('status', ['planned', 'cutting', 'sewing', 'finishing', 'quality', 'completed', 'cancelled'])->default('planned');
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['business_type', 'status']);
        });

        Schema::create('garment_production_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_order_id')->constrained('garment_production_orders')->cascadeOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->string('size', 40)->nullable();
            $table->string('color', 60)->nullable();
            $table->integer('quantity')->default(0);
            $table->string('stage', 40)->default('planned');
            $table->timestamps();
        });

        Schema::create('garment_purchase_plans', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('plan_number', 40)->unique();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->string('season', 40)->nullable();
            $table->foreignId('collection_id')->nullable()->constrained('garment_collections')->nullOnDelete();
            $table->enum('status', ['draft', 'approved', 'ordered', 'received', 'cancelled'])->default('draft');
            $table->decimal('total_cost', 12, 2)->default(0);
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['business_type', 'status']);
        });

        Schema::create('garment_purchase_plan_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('garment_purchase_plans')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->foreignId('fabric_id')->nullable()->constrained('garment_fabrics')->nullOnDelete();
            $table->integer('quantity')->default(0);
            $table->decimal('expected_cost', 12, 2)->default(0);
            $table->integer('received_qty')->default(0);
            $table->timestamps();
        });

        Schema::create('garment_store_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->string('transfer_number', 40)->unique();
            $table->foreignId('from_branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('to_branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->enum('status', ['pending', 'in_transit', 'received', 'cancelled'])->default('pending');
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['business_type', 'status']);
        });

        Schema::create('garment_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transfer_id')->constrained('garment_store_transfers')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->integer('quantity')->default(0);
            $table->integer('received_qty')->default(0);
            $table->timestamps();
        });

        Schema::create('garment_commission_rules', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->foreignId('staff_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->decimal('rate_percent', 5, 2)->default(0);
            $table->decimal('flat_amount', 12, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('garment_commission_records', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->foreignId('rule_id')->nullable()->constrained('garment_commission_rules')->nullOnDelete();
            $table->foreignId('staff_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('pos_order_id')->nullable()->constrained('pos_orders')->nullOnDelete();
            $table->foreignId('pos_order_item_id')->nullable()->constrained('pos_order_items')->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->decimal('sale_amount', 12, 2)->default(0);
            $table->decimal('commission_amount', 12, 2)->default(0);
            $table->enum('status', ['pending', 'paid'])->default('pending');
            $table->string('period', 20)->nullable(); // YYYY-MM
            $table->timestamps();
            $table->index(['business_type', 'status']);
        });

        Schema::create('garment_consignment_stocks', function (Blueprint $table) {
            $table->id();
            $table->string('business_type', 40)->nullable()->index();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->string('consignor_name', 150)->nullable();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('variant_id')->nullable()->constrained('product_variants')->nullOnDelete();
            $table->integer('quantity_received')->default(0);
            $table->integer('quantity_sold')->default(0);
            $table->integer('quantity_returned')->default(0);
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->decimal('selling_price', 12, 2)->default(0);
            $table->enum('status', ['active', 'closed'])->default('active');
            $table->timestamp('received_at')->nullable();
            $table->timestamps();
            $table->index(['business_type', 'status']);
        });

        // ---- Additive columns on existing tables ------------------------------
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedBigInteger('collection_id')->nullable()->after('season')->index();
            $table->unsignedBigInteger('style_id')->nullable()->after('collection_id')->index();
            $table->unsignedBigInteger('fabric_id')->nullable()->after('style_id')->index();
            $table->unsignedBigInteger('size_chart_id')->nullable()->after('fabric_id')->index();
        });

        // Per-variant markdown: a seasonal markdown applied to one size/colour
        // combination without touching the product-level discount.
        Schema::table('product_variants', function (Blueprint $table) {
            $table->decimal('discount_percent', 5, 2)->default(0)->after('purchase_price');
        });

        Schema::table('tailoring_orders', function (Blueprint $table) {
            $table->foreignId('fabric_id')->nullable()->after('product_id')->constrained('garment_fabrics')->nullOnDelete();
            $table->foreignId('style_id')->nullable()->after('fabric_id')->constrained('garment_styles')->nullOnDelete();
            $table->foreignId('measurement_profile_id')->nullable()->after('style_id')->constrained('customer_measurement_profiles')->nullOnDelete();
            $table->string('design_instructions', 1000)->nullable()->after('description');
            $table->integer('quantity')->default(1)->after('design_instructions');
        });
    }

    public function down(): void
    {
        Schema::table('tailoring_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fabric_id');
            $table->dropConstrainedForeignId('style_id');
            $table->dropConstrainedForeignId('measurement_profile_id');
            $table->dropColumn(['design_instructions', 'quantity']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['collection_id', 'style_id', 'fabric_id', 'size_chart_id']);
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn('discount_percent');
        });

        Schema::dropIfExists('garment_consignment_stocks');
        Schema::dropIfExists('garment_commission_records');
        Schema::dropIfExists('garment_commission_rules');
        Schema::dropIfExists('garment_transfer_items');
        Schema::dropIfExists('garment_store_transfers');
        Schema::dropIfExists('garment_purchase_plan_items');
        Schema::dropIfExists('garment_purchase_plans');
        Schema::dropIfExists('garment_production_items');
        Schema::dropIfExists('garment_production_orders');
        Schema::dropIfExists('garment_fabric_movements');
        Schema::dropIfExists('garment_fabric_stocks');
        Schema::dropIfExists('garment_loyalty_tiers');
        Schema::dropIfExists('garment_bundle_items');
        Schema::dropIfExists('garment_outfit_bundles');
        Schema::dropIfExists('garment_lookbook_items');
        Schema::dropIfExists('garment_lookbooks');
        Schema::dropIfExists('garment_markdowns');
        Schema::dropIfExists('garment_seasonal_prices');
        Schema::dropIfExists('garment_order_payments');
        Schema::dropIfExists('garment_custom_orders');
        Schema::dropIfExists('garment_alterations');
        Schema::dropIfExists('customer_measurement_profiles');
        Schema::dropIfExists('garment_size_charts');
        Schema::dropIfExists('garment_collections');
        Schema::dropIfExists('garment_styles');
        Schema::dropIfExists('garment_fabrics');
        Schema::dropIfExists('garment_colors');
        Schema::dropIfExists('garment_sizes');
    }
};
