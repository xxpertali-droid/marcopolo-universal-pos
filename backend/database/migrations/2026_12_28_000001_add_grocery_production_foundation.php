<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive grocery vertical foundation.
     *
     * This migration is intentionally lossless: it widens quantity columns that
     * previously truncated fractional weights, adds optional grocery metadata
     * (PLU, food/storage type, shelf life, batch tracking), and creates the
     * grocery-only documents (bundles, shopping lists, deposit packaging,
     * daily prices, batch allocations). No existing column is dropped or renamed.
     */
    public function up(): void
    {
        Schema::table('units', function (Blueprint $table) {
            if (! Schema::hasColumn('units', 'dimension')) {
                $table->string('dimension', 20)->nullable()->after('symbol');
            }
            if (! Schema::hasColumn('units', 'base_factor')) {
                $table->decimal('base_factor', 24, 9)->default(1)->after('dimension');
            }
            if (! Schema::hasColumn('units', 'is_system')) {
                $table->boolean('is_system')->default(false)->after('base_factor');
            }
        });

        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'plu')) {
                $table->string('plu', 32)->nullable()->index()->after('barcode');
            }
            if (! Schema::hasColumn('products', 'food_type')) {
                $table->string('food_type', 32)->nullable()->after('perishable');
            }
            if (! Schema::hasColumn('products', 'storage_type')) {
                $table->string('storage_type', 32)->nullable()->after('food_type');
            }
            if (! Schema::hasColumn('products', 'shelf_life_days')) {
                $table->unsignedInteger('shelf_life_days')->nullable()->after('storage_type');
            }
            if (! Schema::hasColumn('products', 'batch_tracking')) {
                $table->boolean('batch_tracking')->default(false)->after('shelf_life_days');
            }
        });

        Schema::table('branches', function (Blueprint $table) {
            if (! Schema::hasColumn('branches', 'is_warehouse')) {
                $table->boolean('is_warehouse')->default(false)->after('is_active')->index();
            }
        });

        // Fractional quantities: widen every quantity that can represent kg / g / L / ml.
        Schema::table('product_batches', function (Blueprint $table) {
            $table->decimal('quantity', 12, 3)->default(0)->change();
        });
        Schema::table('purchase_items', function (Blueprint $table) {
            $table->decimal('quantity', 12, 3)->change();
            $table->decimal('received_quantity', 12, 3)->default(0)->change();
            if (! Schema::hasColumn('purchase_items', 'expiry_date')) {
                $table->date('expiry_date')->nullable()->after('unit_cost');
            }
            if (! Schema::hasColumn('purchase_items', 'batch_number')) {
                $table->string('batch_number', 64)->nullable()->after('expiry_date');
            }
            if (! Schema::hasColumn('purchase_items', 'product_batch_id')) {
                $table->foreignId('product_batch_id')->nullable()->after('batch_number')
                    ->constrained('product_batches')->nullOnDelete();
            }
        });
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->decimal('quantity', 12, 3)->change();
            if (! Schema::hasColumn('stock_transfers', 'batch_id')) {
                $table->foreignId('batch_id')->nullable()->after('quantity')
                    ->constrained('product_batches')->nullOnDelete();
            }
        });
        Schema::table('stock_count_items', function (Blueprint $table) {
            $table->decimal('system_quantity', 12, 3)->default(0)->change();
            $table->decimal('counted_quantity', 12, 3)->nullable()->change();
            $table->decimal('variance', 12, 3)->default(0)->change();
        });
        Schema::table('inventory', function (Blueprint $table) {
            $table->decimal('quantity', 12, 3)->default(0)->change();
            $table->decimal('reserved_quantity', 12, 3)->default(0)->change();
            $table->decimal('reorder_level', 12, 3)->default(0)->change();
        });
        Schema::table('wastages', function (Blueprint $table) {
            if (! Schema::hasColumn('wastages', 'batch_id')) {
                $table->foreignId('batch_id')->nullable()->after('product_id')
                    ->constrained('product_batches')->nullOnDelete();
            }
            if (! Schema::hasColumn('wastages', 'spoilage_type')) {
                $table->string('spoilage_type', 32)->nullable()->after('reason');
            }
        });
        Schema::table('pos_order_items', function (Blueprint $table) {
            if (! Schema::hasColumn('pos_order_items', 'weight_value')) {
                $table->decimal('weight_value', 12, 3)->nullable()->after('weight_kg');
            }
            if (! Schema::hasColumn('pos_order_items', 'weight_unit')) {
                $table->string('weight_unit', 16)->nullable()->after('weight_value');
            }
        });

        if (! Schema::hasTable('pos_order_item_batches')) {
            Schema::create('pos_order_item_batches', function (Blueprint $table) {
                $table->id();
                $table->foreignId('pos_order_item_id')->constrained('pos_order_items')->cascadeOnDelete();
                $table->foreignId('product_batch_id')->constrained('product_batches')->restrictOnDelete();
                $table->decimal('quantity', 12, 3);
                $table->timestamps();
                $table->index('pos_order_item_id');
            });
        }

        if (! Schema::hasTable('grocery_bundles')) {
            Schema::create('grocery_bundles', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('sku', 64)->nullable();
                $table->decimal('price', 12, 2)->default(0);
                $table->string('business_type', 32)->nullable()->index();
                $table->boolean('is_active')->default(true);
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('grocery_bundle_items')) {
            Schema::create('grocery_bundle_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('grocery_bundle_id')->constrained('grocery_bundles')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
                $table->decimal('quantity', 12, 3)->default(1);
                $table->timestamps();
                $table->unique(['grocery_bundle_id', 'product_id']);
            });
        }

        if (! Schema::hasTable('shopping_lists')) {
            Schema::create('shopping_lists', function (Blueprint $table) {
                $table->id();
                $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
                $table->string('name');
                $table->string('status', 20)->default('open');
                $table->string('business_type', 32)->nullable()->index();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('shopping_list_items')) {
            Schema::create('shopping_list_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('shopping_list_id')->constrained('shopping_lists')->cascadeOnDelete();
                $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
                $table->string('product_name');
                $table->decimal('quantity', 12, 3)->default(1);
                $table->string('unit', 32)->nullable();
                $table->boolean('checked')->default(false);
                $table->string('notes')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('deposit_packaging')) {
            Schema::create('deposit_packaging', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('packaging_type', 32)->default('crate');
                $table->decimal('deposit_amount', 12, 2)->default(0);
                $table->string('business_type', 32)->nullable()->index();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('packaging_deposits')) {
            Schema::create('packaging_deposits', function (Blueprint $table) {
                $table->id();
                $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
                $table->foreignId('deposit_packaging_id')->constrained('deposit_packaging')->restrictOnDelete();
                $table->decimal('quantity', 12, 3)->default(0);
                $table->decimal('deposit_amount', 12, 2)->default(0);
                $table->string('status', 20)->default('issued');
                $table->string('business_type', 32)->nullable()->index();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('issued_at')->nullable();
                $table->timestamp('returned_at')->nullable();
                $table->string('notes')->nullable();
                $table->timestamps();
                $table->index(['customer_id', 'status']);
            });
        }

        if (! Schema::hasTable('daily_prices')) {
            Schema::create('daily_prices', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->date('price_date');
                $table->decimal('purchase_price', 12, 2)->nullable();
                $table->decimal('selling_price', 12, 2)->nullable();
                $table->string('business_type', 32)->nullable()->index();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('notes')->nullable();
                $table->timestamps();
                $table->unique(['product_id', 'price_date']);
            });
        }
    }

    public function down(): void
    {
        foreach (['daily_prices', 'packaging_deposits', 'deposit_packaging', 'shopping_list_items', 'shopping_lists', 'grocery_bundle_items', 'grocery_bundles', 'pos_order_item_batches'] as $table) {
            Schema::dropIfExists($table);
        }
        // Widened quantity columns are intentionally not narrowed on rollback:
        // narrowing could truncate real fractional stock / sales history.
    }
};
