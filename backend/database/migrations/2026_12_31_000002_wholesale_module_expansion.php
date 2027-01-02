<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wholesale / Distribution module expansion.
 *
 * Additive only: new tables + nullable/defaulted columns on existing tables.
 * No existing column is renamed or dropped; every new column has a safe default
 * so legacy rows keep working unchanged.
 *
 * Covers: territories, vehicles, tiered pricing, customer price lists, bulk
 * discounts, sales orders + partial fulfilment/backorders, picking/packing/
 * dispatch/delivery shipments, sales returns, distributor commissions, credit
 * reminders, customer portal tokens and ledger due dates.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---- Territories ----------------------------------------------------
        Schema::create('territories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code', 40)->nullable()->unique();
            $table->string('region', 120)->nullable();
            $table->string('manager_name', 120)->nullable();
            $table->string('business_type', 40)->nullable()->index();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // ---- Vehicles -------------------------------------------------------
        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('plate_number', 40)->nullable()->unique();
            $table->string('type', 40)->nullable(); // truck | van | pickup | bike
            $table->decimal('capacity_kg', 12, 2)->nullable();
            $table->string('driver_name', 120)->nullable();
            $table->string('driver_phone', 30)->nullable();
            $table->foreignId('route_id')->nullable()->constrained('routes')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->string('business_type', 40)->nullable()->index();
            $table->timestamps();
        });

        // ---- Pricing --------------------------------------------------------
        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'distributor_price')) {
                $table->decimal('distributor_price', 10, 2)->nullable()->after('wholesale_price');
            }
        });

        Schema::create('product_price_tiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->nullable()->constrained('products')->cascadeOnDelete();
            $table->string('price_level', 20)->nullable(); // retail | wholesale | dealer | distributor | null = all
            $table->decimal('min_quantity', 12, 3)->default(1);
            $table->decimal('unit_price', 12, 2)->nullable();
            $table->decimal('discount_percent', 6, 2)->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('business_type', 40)->nullable()->index();
            $table->timestamps();

            $table->index(['product_id', 'price_level']);
        });

        Schema::create('customer_price_lists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->cascadeOnDelete();
            $table->decimal('unit_price', 12, 2)->nullable();
            $table->decimal('discount_percent', 6, 2)->nullable();
            $table->decimal('min_quantity', 12, 3)->default(0);
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['customer_id', 'product_id']);
        });

        Schema::create('bulk_discounts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->foreignId('product_id')->nullable()->constrained('products')->cascadeOnDelete();
            $table->decimal('min_quantity', 12, 3)->default(1);
            $table->decimal('discount_percent', 6, 2);
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('business_type', 40)->nullable()->index();
            $table->timestamps();
        });

        // ---- Network / people extensions -----------------------------------
        Schema::table('customers', function (Blueprint $table) {
            if (! Schema::hasColumn('customers', 'is_distributor')) {
                $table->boolean('is_distributor')->default(false)->after('price_level');
            }
            if (! Schema::hasColumn('customers', 'distributor_commission_percent')) {
                $table->decimal('distributor_commission_percent', 6, 2)->default(0)->after('is_distributor');
            }
            if (! Schema::hasColumn('customers', 'territory_id')) {
                $table->foreignId('territory_id')->nullable()->after('route_id')->constrained('territories')->nullOnDelete();
            }
            if (! Schema::hasColumn('customers', 'credit_hold')) {
                $table->boolean('credit_hold')->default(false)->after('credit_due_days');
            }
            if (! Schema::hasColumn('customers', 'portal_token')) {
                $table->string('portal_token', 80)->nullable()->unique()->after('credit_hold');
            }
        });

        Schema::table('salesmen', function (Blueprint $table) {
            if (! Schema::hasColumn('salesmen', 'email')) {
                $table->string('email')->nullable()->after('phone');
            }
            if (! Schema::hasColumn('salesmen', 'territory_id')) {
                $table->foreignId('territory_id')->nullable()->after('email')->constrained('territories')->nullOnDelete();
            }
            if (! Schema::hasColumn('salesmen', 'monthly_target')) {
                $table->decimal('monthly_target', 14, 2)->default(0)->after('commission_percent');
            }
        });

        Schema::table('routes', function (Blueprint $table) {
            if (! Schema::hasColumn('routes', 'territory_id')) {
                $table->foreignId('territory_id')->nullable()->after('name')->constrained('territories')->nullOnDelete();
            }
            if (! Schema::hasColumn('routes', 'day_of_week')) {
                $table->string('day_of_week', 12)->nullable()->after('territory_id');
            }
            if (! Schema::hasColumn('routes', 'vehicle_id')) {
                $table->foreignId('vehicle_id')->nullable()->after('day_of_week')->constrained('vehicles')->nullOnDelete();
            }
        });

        // ---- Ledger due dates ----------------------------------------------
        Schema::table('customer_ledger_entries', function (Blueprint $table) {
            if (! Schema::hasColumn('customer_ledger_entries', 'due_date')) {
                $table->date('due_date')->nullable()->after('balance_after');
            }
        });
        Schema::table('supplier_ledger_entries', function (Blueprint $table) {
            if (! Schema::hasColumn('supplier_ledger_entries', 'due_date')) {
                $table->date('due_date')->nullable()->after('balance_after');
            }
        });

        // ---- Sales orders + fulfilment -------------------------------------
        Schema::create('sales_orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_number', 40)->unique();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('salesman_id')->nullable()->constrained('salesmen')->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete(); // warehouse
            $table->string('status', 30)->default('draft'); // draft|confirmed|picking|packed|dispatched|partially_delivered|delivered|invoiced|cancelled
            $table->date('order_date');
            $table->date('required_date')->nullable();
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('tax', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->string('notes', 500)->nullable();
            $table->foreignId('pos_order_id')->nullable()->constrained('pos_orders')->nullOnDelete();
            $table->string('invoice_number', 60)->nullable();
            $table->string('business_type', 40)->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['customer_id', 'status']);
            $table->index('order_date');
        });

        Schema::create('sales_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('product_name', 150);
            $table->decimal('quantity', 12, 3);
            $table->decimal('fulfilled_quantity', 12, 3)->default(0);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('line_total', 14, 2)->default(0);
            $table->foreignId('batch_id')->nullable()->constrained('product_batches')->nullOnDelete();
            $table->timestamps();

            $table->index('product_id');
        });

        Schema::create('sales_order_shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->string('shipment_number', 40)->unique();
            $table->foreignId('warehouse_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->string('driver_name', 120)->nullable();
            $table->string('status', 20)->default('pending'); // pending|picking|packed|dispatched|delivered|cancelled
            $table->timestamp('picked_at')->nullable();
            $table->timestamp('packed_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('pos_order_id')->nullable()->constrained('pos_orders')->nullOnDelete();
            $table->string('business_type', 40)->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['sales_order_id', 'status']);
        });

        Schema::create('sales_order_shipment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_order_shipment_id')->constrained('sales_order_shipments')->cascadeOnDelete();
            $table->foreignId('sales_order_item_id')->constrained('sales_order_items')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('product_batches')->nullOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->timestamps();
        });

        // ---- Returns --------------------------------------------------------
        Schema::create('sales_returns', function (Blueprint $table) {
            $table->id();
            $table->string('return_number', 40)->unique();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('pos_order_id')->nullable()->constrained('pos_orders')->nullOnDelete();
            $table->foreignId('sales_order_id')->nullable()->constrained('sales_orders')->nullOnDelete();
            $table->date('return_date');
            $table->string('reason', 255)->nullable();
            $table->decimal('subtotal', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);
            $table->boolean('restock')->default(true);
            $table->string('refund_method', 20)->default('credit_note'); // credit_note | cash | bank
            $table->string('status', 20)->default('completed');
            $table->string('notes', 500)->nullable();
            $table->string('business_type', 40)->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['customer_id', 'return_date']);
        });

        Schema::create('sales_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_return_id')->constrained('sales_returns')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('product_batch_id')->nullable()->constrained('product_batches')->nullOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('line_total', 14, 2);
            $table->boolean('restock')->default(true);
            $table->timestamps();
        });

        // ---- Distributor commissions ---------------------------------------
        Schema::create('distributor_commissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('salesman_id')->nullable()->constrained('salesmen')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('pos_order_id')->nullable()->constrained('pos_orders')->nullOnDelete();
            $table->foreignId('sales_order_id')->nullable()->constrained('sales_orders')->nullOnDelete();
            $table->decimal('base_amount', 14, 2)->default(0);
            $table->decimal('commission_percent', 6, 2)->default(0);
            $table->decimal('commission_amount', 14, 2)->default(0);
            $table->string('status', 20)->default('pending'); // pending|approved|paid
            $table->date('earned_on');
            $table->string('reference', 80)->nullable();
            $table->string('business_type', 40)->nullable()->index();
            $table->timestamps();

            $table->index(['salesman_id', 'status']);
            $table->index('pos_order_id');
        });

        // ---- Credit reminders ----------------------------------------------
        Schema::create('credit_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->decimal('amount_due', 14, 2)->default(0);
            $table->decimal('overdue_amount', 14, 2)->default(0);
            $table->date('due_date')->nullable();
            $table->string('channel', 20)->default('internal'); // internal | sms | whatsapp | email
            $table->string('status', 20)->default('pending'); // pending | sent | dismissed
            $table->string('message', 500)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('business_type', 40)->nullable()->index();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['customer_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_reminders');
        Schema::dropIfExists('distributor_commissions');
        Schema::dropIfExists('sales_return_items');
        Schema::dropIfExists('sales_returns');
        Schema::dropIfExists('sales_order_shipment_items');
        Schema::dropIfExists('sales_order_shipments');
        Schema::dropIfExists('sales_order_items');
        Schema::dropIfExists('sales_orders');
        Schema::dropIfExists('bulk_discounts');
        Schema::dropIfExists('customer_price_lists');
        Schema::dropIfExists('product_price_tiers');

        Schema::table('customer_ledger_entries', function (Blueprint $table) {
            if (Schema::hasColumn('customer_ledger_entries', 'due_date')) {
                $table->dropColumn('due_date');
            }
        });
        Schema::table('supplier_ledger_entries', function (Blueprint $table) {
            if (Schema::hasColumn('supplier_ledger_entries', 'due_date')) {
                $table->dropColumn('due_date');
            }
        });

        Schema::table('routes', function (Blueprint $table) {
            if (Schema::hasColumn('routes', 'vehicle_id')) {
                $table->dropConstrainedForeignId('vehicle_id');
            }
            if (Schema::hasColumn('routes', 'territory_id')) {
                $table->dropConstrainedForeignId('territory_id');
            }
            if (Schema::hasColumn('routes', 'day_of_week')) {
                $table->dropColumn('day_of_week');
            }
        });
        Schema::table('salesmen', function (Blueprint $table) {
            if (Schema::hasColumn('salesmen', 'territory_id')) {
                $table->dropConstrainedForeignId('territory_id');
            }
            if (Schema::hasColumn('salesmen', 'email')) {
                $table->dropColumn('email');
            }
            if (Schema::hasColumn('salesmen', 'monthly_target')) {
                $table->dropColumn('monthly_target');
            }
        });
        Schema::table('customers', function (Blueprint $table) {
            if (Schema::hasColumn('customers', 'territory_id')) {
                $table->dropConstrainedForeignId('territory_id');
            }
            foreach (['is_distributor', 'distributor_commission_percent', 'credit_hold', 'portal_token'] as $col) {
                if (Schema::hasColumn('customers', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'distributor_price')) {
                $table->dropColumn('distributor_price');
            }
        });

        Schema::dropIfExists('vehicles');
        Schema::dropIfExists('territories');
    }
};
