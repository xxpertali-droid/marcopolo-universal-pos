<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive Bakery production-engine expansion.
 *
 * Every statement is additive: new tables are created and existing tables gain
 * only nullable / defaulted columns. No existing column is renamed, narrowed or
 * dropped, so the currently installed Bakery business keeps every recipe,
 * ingredient, batch, cake order, wastage and transaction untouched.
 *
 *   recipe_versions / recipe_version_ingredients  versioned recipe snapshots
 *   ovens                                          oven register + capacity
 *   production_orders / production_order_items     the production workflow
 *   production_stages                              per-item stage tracking
 *   production_reservations                        ingredient reservations
 *   production_consumptions / production_wastages  actual consumption + waste
 *   bakery_substitutions                           ingredient substitution rules
 *   bakery_overheads / bakery_labour_rates         overhead + labour costing
 *   bakery_production_costs                        profitability snapshot
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---- Recipes: versions, costing fields, shelf life --------------------
        Schema::table('recipes', function (Blueprint $table) {
            if (! Schema::hasColumn('recipes', 'shelf_life_days')) {
                $table->unsignedInteger('shelf_life_days')->nullable()->after('cost');
            }
            if (! Schema::hasColumn('recipes', 'packaging_cost')) {
                $table->decimal('packaging_cost', 12, 2)->default(0)->after('shelf_life_days');
            }
            if (! Schema::hasColumn('recipes', 'labour_minutes')) {
                $table->unsignedInteger('labour_minutes')->default(0)->after('packaging_cost');
            }
            if (! Schema::hasColumn('recipes', 'is_active')) {
                $table->boolean('is_active')->default(true)->after('labour_minutes');
            }
            if (! Schema::hasColumn('recipes', 'current_version_id')) {
                $table->unsignedBigInteger('current_version_id')->nullable()->after('is_active');
            }
        });

        Schema::table('recipe_ingredients', function (Blueprint $table) {
            if (! Schema::hasColumn('recipe_ingredients', 'wastage_percent')) {
                $table->decimal('wastage_percent', 6, 2)->default(0)->after('unit');
            }
            if (! Schema::hasColumn('recipe_ingredients', 'notes')) {
                $table->string('notes', 255)->nullable()->after('wastage_percent');
            }
        });

        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'shelf_life_days')) {
                $table->unsignedInteger('shelf_life_days')->nullable()->after('expiry_date');
            }
            if (! Schema::hasColumn('products', 'is_seasonal')) {
                $table->boolean('is_seasonal')->default(false)->after('shelf_life_days');
            }
            if (! Schema::hasColumn('products', 'season_name')) {
                $table->string('season_name', 80)->nullable()->after('is_seasonal');
            }
            if (! Schema::hasColumn('products', 'is_packaging')) {
                $table->boolean('is_packaging')->default(false)->after('season_name');
            }
            if (! Schema::hasColumn('products', 'is_semi_finished')) {
                $table->boolean('is_semi_finished')->default(false)->after('is_packaging');
            }
            if (! Schema::hasColumn('products', 'production_stage')) {
                $table->string('production_stage', 24)->nullable()->after('is_semi_finished');
            }
        });

        // ---- Recipe versions ---------------------------------------------------
        Schema::create('recipe_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recipe_id')->constrained('recipes')->cascadeOnDelete();
            $table->unsignedInteger('version_number')->default(1);
            $table->string('notes')->nullable();
            $table->decimal('yield_qty', 10, 3)->default(1);
            $table->decimal('cost', 12, 2)->default(0);
            $table->unsignedInteger('shelf_life_days')->nullable();
            $table->decimal('packaging_cost', 12, 2)->default(0);
            $table->unsignedInteger('labour_minutes')->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['recipe_id', 'version_number']);
        });

        Schema::create('recipe_version_ingredients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recipe_version_id')->constrained('recipe_versions')->cascadeOnDelete();
            $table->foreignId('ingredient_product_id')->constrained('products')->cascadeOnDelete();
            $table->decimal('qty', 12, 3);
            $table->string('unit', 30)->default('unit');
            $table->decimal('wastage_percent', 6, 2)->default(0);
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        // ---- Ovens -------------------------------------------------------------
        Schema::create('ovens', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code', 40)->nullable();
            $table->decimal('capacity_units_per_hour', 10, 2)->default(0);
            $table->decimal('max_tray_weight_kg', 10, 2)->nullable();
            $table->integer('min_temp_c')->default(0);
            $table->integer('max_temp_c')->default(300);
            $table->boolean('is_active')->default(true);
            $table->string('business_type', 32)->nullable()->index();
            $table->timestamps();
        });

        // ---- Production orders (the workflow) ---------------------------------
        Schema::create('production_orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number')->unique();
            $table->foreignId('recipe_id')->constrained('recipes')->restrictOnDelete();
            $table->foreignId('recipe_version_id')->nullable()->constrained('recipe_versions')->nullOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('planned_qty', 12, 3);
            $table->decimal('produced_qty', 12, 3)->default(0);
            $table->decimal('actual_yield', 12, 3)->default(0);
            $table->decimal('expected_yield', 12, 3)->default(0);
            $table->decimal('variance_qty', 12, 3)->default(0);
            $table->decimal('variance_percent', 8, 2)->default(0);
            $table->decimal('yield_percent', 8, 2)->default(0);
            $table->decimal('waste_percent', 8, 2)->default(0);
            $table->decimal('ingredient_cost', 14, 2)->default(0);
            $table->decimal('labour_cost', 14, 2)->default(0);
            $table->decimal('overhead_cost', 14, 2)->default(0);
            $table->decimal('packaging_cost', 14, 2)->default(0);
            $table->decimal('total_cost', 14, 2)->default(0);
            $table->decimal('cost_per_unit', 12, 4)->default(0);
            $table->decimal('selling_price', 12, 2)->default(0);
            $table->decimal('gross_profit', 14, 2)->default(0);
            $table->string('status', 20)->default('draft')->index();
            $table->foreignId('oven_id')->nullable()->constrained('ovens')->nullOnDelete();
            $table->string('stage', 24)->nullable();
            $table->date('scheduled_date')->nullable()->index();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('production_plan_id')->nullable()->constrained('production_plans')->nullOnDelete();
            $table->foreignId('production_plan_item_id')->nullable()->constrained('production_plan_items')->nullOnDelete();
            $table->foreignId('source_cake_order_id')->nullable()->constrained('cake_orders')->nullOnDelete();
            $table->foreignId('product_batch_id')->nullable()->constrained('product_batches')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->string('business_type', 32)->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('production_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_order_id')->constrained('production_orders')->cascadeOnDelete();
            $table->foreignId('ingredient_product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('required_qty', 12, 3);
            $table->decimal('reserved_qty', 12, 3)->default(0);
            $table->decimal('consumed_qty', 12, 3)->default(0);
            $table->decimal('wasted_qty', 12, 3)->default(0);
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->decimal('line_cost', 14, 2)->default(0);
            $table->string('unit', 30)->default('unit');
            $table->timestamps();
        });

        Schema::create('production_stages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_order_id')->constrained('production_orders')->cascadeOnDelete();
            $table->foreignId('production_order_item_id')->nullable()->constrained('production_order_items')->cascadeOnDelete();
            $table->string('stage', 24);
            $table->string('status', 20)->default('pending');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('oven_id')->nullable()->constrained('ovens')->nullOnDelete();
            $table->decimal('temperature_c', 8, 2)->nullable();
            $table->integer('duration_minutes')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['production_order_id', 'stage']);
        });

        Schema::create('production_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_order_id')->constrained('production_orders')->cascadeOnDelete();
            $table->foreignId('ingredient_product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->string('status', 20)->default('reserved');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['production_order_id', 'status']);
        });

        Schema::create('production_consumptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_order_id')->constrained('production_orders')->cascadeOnDelete();
            $table->foreignId('ingredient_product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('planned_qty', 12, 3)->default(0);
            $table->decimal('actual_qty', 12, 3)->default(0);
            $table->decimal('variance_qty', 12, 3)->default(0);
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->decimal('total_cost', 14, 2)->default(0);
            $table->string('unit', 30)->default('unit');
            $table->timestamps();
        });

        Schema::create('production_wastages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_order_id')->constrained('production_orders')->cascadeOnDelete();
            $table->foreignId('ingredient_product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->string('reason', 80)->nullable();
            $table->decimal('cost', 14, 2)->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('bakery_substitutions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ingredient_product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('substitute_product_id')->constrained('products')->cascadeOnDelete();
            $table->decimal('conversion_ratio', 10, 4)->default(1);
            $table->decimal('cost_impact_percent', 8, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->string('business_type', 32)->nullable()->index();
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('bakery_overheads', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->decimal('amount_per_period', 14, 2)->default(0);
            $table->string('basis', 30)->default('per_unit');
            $table->decimal('per_unit_amount', 14, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->string('business_type', 32)->nullable()->index();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('bakery_labour_rates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->decimal('hourly_rate', 12, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->string('business_type', 32)->nullable()->index();
            $table->timestamps();
        });

        Schema::create('bakery_production_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_order_id')->constrained('production_orders')->cascadeOnDelete();
            $table->foreignId('production_batch_id')->nullable()->constrained('production_batches')->nullOnDelete();
            $table->decimal('ingredient_cost', 14, 2)->default(0);
            $table->decimal('labour_cost', 14, 2)->default(0);
            $table->decimal('overhead_cost', 14, 2)->default(0);
            $table->decimal('packaging_cost', 14, 2)->default(0);
            $table->decimal('total_cost', 14, 2)->default(0);
            $table->decimal('cost_per_unit', 12, 4)->default(0);
            $table->decimal('revenue', 14, 2)->default(0);
            $table->decimal('gross_profit', 14, 2)->default(0);
            $table->string('business_type', 32)->nullable()->index();
            $table->timestamps();
        });

        // ---- Enrich existing workflow tables ----------------------------------
        Schema::table('production_batches', function (Blueprint $table) {
            if (! Schema::hasColumn('production_batches', 'production_order_id')) {
                $table->foreignId('production_order_id')->nullable()->after('recipe_id')
                    ->constrained('production_orders')->nullOnDelete();
            }
            if (! Schema::hasColumn('production_batches', 'product_batch_id')) {
                $table->foreignId('product_batch_id')->nullable()->after('production_order_id')
                    ->constrained('product_batches')->nullOnDelete();
            }
            if (! Schema::hasColumn('production_batches', 'batch_number')) {
                $table->string('batch_number', 80)->nullable()->after('product_batch_id');
            }
            if (! Schema::hasColumn('production_batches', 'expiry_date')) {
                $table->date('expiry_date')->nullable()->after('batch_number');
            }
            if (! Schema::hasColumn('production_batches', 'actual_yield')) {
                $table->decimal('actual_yield', 12, 3)->nullable()->after('qty_produced');
            }
            if (! Schema::hasColumn('production_batches', 'unit_cost')) {
                $table->decimal('unit_cost', 12, 4)->nullable()->after('cost');
            }
            if (! Schema::hasColumn('production_batches', 'yield_percent')) {
                $table->decimal('yield_percent', 8, 2)->nullable()->after('unit_cost');
            }
            if (! Schema::hasColumn('production_batches', 'waste_percent')) {
                $table->decimal('waste_percent', 8, 2)->nullable()->after('yield_percent');
            }
            if (! Schema::hasColumn('production_batches', 'status')) {
                $table->string('status', 20)->default('completed')->after('waste_percent');
            }
        });

        Schema::table('cake_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('cake_orders', 'size')) {
                $table->string('size', 60)->nullable()->after('flavour');
            }
            if (! Schema::hasColumn('cake_orders', 'filling')) {
                $table->string('filling', 120)->nullable()->after('size');
            }
            if (! Schema::hasColumn('cake_orders', 'toppings')) {
                $table->text('toppings')->nullable()->after('filling');
            }
            if (! Schema::hasColumn('cake_orders', 'decoration_instructions')) {
                $table->text('decoration_instructions')->nullable()->after('toppings');
            }
            if (! Schema::hasColumn('cake_orders', 'scheduled_for')) {
                $table->timestamp('scheduled_for')->nullable()->after('delivery_address');
            }
            if (! Schema::hasColumn('cake_orders', 'pickup_reminder_at')) {
                $table->timestamp('pickup_reminder_at')->nullable()->after('scheduled_for');
            }
            if (! Schema::hasColumn('cake_orders', 'production_order_id')) {
                $table->foreignId('production_order_id')->nullable()->after('pickup_reminder_at')
                    ->constrained('production_orders')->nullOnDelete();
            }
            if (! Schema::hasColumn('cake_orders', 'is_wholesale')) {
                $table->boolean('is_wholesale')->default(false)->after('production_order_id');
            }
        });

        Schema::table('wastages', function (Blueprint $table) {
            if (! Schema::hasColumn('wastages', 'production_order_id')) {
                $table->foreignId('production_order_id')->nullable()->after('batch_id')
                    ->constrained('production_orders')->nullOnDelete();
            }
            if (! Schema::hasColumn('wastages', 'batch_number')) {
                $table->string('batch_number', 80)->nullable()->after('production_order_id');
            }
        });
    }

    public function down(): void
    {
        // Reverse only the new tables; the additive columns on existing tables
        // are intentionally left in place so a rollback can never destroy the
        // live bakery's recipe, batch, order or wastage records.
        foreach ([
            'bakery_production_costs', 'bakery_labour_rates', 'bakery_overheads',
            'bakery_substitutions', 'production_wastages', 'production_consumptions',
            'production_reservations', 'production_stages', 'production_order_items',
            'production_orders', 'ovens', 'recipe_version_ingredients', 'recipe_versions',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
