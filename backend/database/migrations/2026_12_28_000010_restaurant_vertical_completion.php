<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Restaurant vertical — operational completion (additive only).
     *
     * Adds the columns and tables needed for the remaining restaurant features
     * without renaming or dropping any existing column/table:
     *
     *  pos_orders
     *    priority            normal | high | urgent (KDS ordering + badge)
     *    scheduled_for       pre-order / scheduled order time
     *    tip_amount          gratuity collected on the bill
     *    tip_waiter_id       waiter the tip is attributed to
     *    channel             pos | qr | online (ordering source)
     *    ready_at            when the kitchen marked the order ready
     *
     *  pos_order_items
     *    course              starter | main | dessert | drink (for KOT grouping)
     *    seat_number         which guest the line belongs to (split by seat)
     *
     *  kitchen_tickets
     *    priority            copied from the order at ticket generation
     *    started_at          when the station began preparing
     *    ready_at            when the station marked it ready
     *
     *  restaurant_tables
     *    section / position_x / position_y already exist (2026_12_06_000033);
     *    nothing to add here.
     *
     *  restaurant_reservations
     *    deposit_amount / deposit_paid / deposit_method / deposit_ref
     *
     *  happy_hours         time-based pricing windows (percent or fixed off)
     *  happy_hour_products the products a window applies to
     *  delivery_zones      already exists (2026_09_29_100632); we only add the
     *                      business_type column so zones are scoped per vertical.
     *  customer_feedback   post-visit rating + comment
     *  qr_menu_tokens      per-table public menu token (QR ordering)
     */
    public function up(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('pos_orders', 'priority')) {
                $table->string('priority', 20)->default('normal')->after('status');
            }
            if (! Schema::hasColumn('pos_orders', 'scheduled_for')) {
                $table->timestamp('scheduled_for')->nullable()->after('priority');
            }
            if (! Schema::hasColumn('pos_orders', 'tip_amount')) {
                $table->decimal('tip_amount', 10, 2)->default(0)->after('service_charge_rate');
            }
            if (! Schema::hasColumn('pos_orders', 'tip_waiter_id')) {
                $table->foreignId('tip_waiter_id')->nullable()->after('tip_amount')
                    ->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('pos_orders', 'channel')) {
                $table->string('channel', 20)->default('pos')->after('order_type');
            }
            if (! Schema::hasColumn('pos_orders', 'ready_at')) {
                $table->timestamp('ready_at')->nullable()->after('served_at');
            }
        });

        Schema::table('pos_order_items', function (Blueprint $table) {
            if (! Schema::hasColumn('pos_order_items', 'course')) {
                $table->string('course', 20)->nullable()->after('product_name');
            }
            if (! Schema::hasColumn('pos_order_items', 'seat_number')) {
                $table->unsignedSmallInteger('seat_number')->nullable()->after('course');
            }
        });

        Schema::table('kitchen_tickets', function (Blueprint $table) {
            if (! Schema::hasColumn('kitchen_tickets', 'priority')) {
                $table->string('priority', 20)->default('normal')->after('status');
            }
            if (! Schema::hasColumn('kitchen_tickets', 'started_at')) {
                $table->timestamp('started_at')->nullable()->after('printed_at');
            }
            if (! Schema::hasColumn('kitchen_tickets', 'ready_at')) {
                $table->timestamp('ready_at')->nullable()->after('started_at');
            }
        });

        Schema::table('restaurant_reservations', function (Blueprint $table) {
            if (! Schema::hasColumn('restaurant_reservations', 'deposit_amount')) {
                $table->decimal('deposit_amount', 10, 2)->default(0)->after('guests_count');
            }
            if (! Schema::hasColumn('restaurant_reservations', 'deposit_paid')) {
                $table->boolean('deposit_paid')->default(false)->after('deposit_amount');
            }
            if (! Schema::hasColumn('restaurant_reservations', 'deposit_method')) {
                $table->string('deposit_method', 30)->nullable()->after('deposit_paid');
            }
            if (! Schema::hasColumn('restaurant_reservations', 'deposit_ref')) {
                $table->string('deposit_ref', 100)->nullable()->after('deposit_method');
            }
        });

        Schema::table('delivery_zones', function (Blueprint $table) {
            if (! Schema::hasColumn('delivery_zones', 'business_type')) {
                $table->string('business_type')->nullable()->index()->after('name');
            }
        });

        if (! Schema::hasTable('happy_hours')) {
            Schema::create('happy_hours', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('business_type')->nullable()->index();
                // 0 = Sunday .. 6 = Saturday; comma list, or null = every day.
                $table->string('days', 50)->nullable();
                $table->string('start_time', 5);
                $table->string('end_time', 5);
                $table->enum('discount_type', ['percent', 'fixed'])->default('percent');
                $table->decimal('discount_value', 10, 2)->default(0);
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('happy_hour_products')) {
            Schema::create('happy_hour_products', function (Blueprint $table) {
                $table->id();
                $table->foreignId('happy_hour_id')->constrained('happy_hours')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['happy_hour_id', 'product_id']);
            });
        }

        if (! Schema::hasTable('customer_feedback')) {
            Schema::create('customer_feedback', function (Blueprint $table) {
                $table->id();
                $table->string('business_type')->nullable()->index();
                $table->foreignId('pos_order_id')->nullable()->constrained('pos_orders')->nullOnDelete();
                $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
                $table->foreignId('restaurant_table_id')->nullable()->constrained('restaurant_tables')->nullOnDelete();
                $table->foreignId('waiter_id')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedTinyInteger('rating')->default(5);
                $table->text('comment')->nullable();
                $table->string('channel', 20)->default('pos');
                $table->timestamps();

                $table->index('rating');
            });
        }

        if (! Schema::hasTable('qr_menu_tokens')) {
            Schema::create('qr_menu_tokens', function (Blueprint $table) {
                $table->id();
                $table->foreignId('restaurant_table_id')->nullable()->constrained('restaurant_tables')->nullOnDelete();
                $table->string('token', 64)->unique();
                $table->boolean('is_active')->default(true);
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();

                $table->index('is_active');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('qr_menu_tokens');
        Schema::dropIfExists('customer_feedback');
        Schema::dropIfExists('happy_hour_products');
        Schema::dropIfExists('happy_hours');

        Schema::table('delivery_zones', function (Blueprint $table) {
            if (Schema::hasColumn('delivery_zones', 'business_type')) {
                $table->dropColumn('business_type');
            }
        });

        Schema::table('restaurant_reservations', function (Blueprint $table) {
            $table->dropColumn(['deposit_amount', 'deposit_paid', 'deposit_method', 'deposit_ref']);
        });

        Schema::table('kitchen_tickets', function (Blueprint $table) {
            $table->dropColumn(['priority', 'started_at', 'ready_at']);
        });

        Schema::table('pos_order_items', function (Blueprint $table) {
            $table->dropColumn(['course', 'seat_number']);
        });

        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tip_waiter_id');
            $table->dropColumn(['priority', 'scheduled_for', 'tip_amount', 'channel', 'ready_at']);
        });
    }
};
