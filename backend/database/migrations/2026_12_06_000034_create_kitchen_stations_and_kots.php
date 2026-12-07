<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Kitchen Order Tickets (KOT) + kitchen stations.
     *
     * A KOT is the ticket a station (kitchen, grill, tandoor, bar) prints when
     * items are ordered. It carries its own lifecycle so a ticket can be
     * reprinted, cancelled or advanced independently of the order.
     *
     *   kitchen_stations     the physical preparation areas a ticket routes to
     *   kitchen_tickets      one KOT per order+station (a KOT is reprintable)
     *   kitchen_ticket_items the lines on a ticket, each bound to the POS order
     *                        item it fulfils
     *
     * `pos_order_items` gains per-item KOT + cancellation state:
     *   kot_status      pending | preparing | ready | served (drives the KDS)
     *   kitchen_ticket_id   the ticket the item was printed on
     *   is_cancelled    soft-cancel flag (keeps the row for audit)
     *   cancelled_at/by the cancellation audit trail
     *   cancellation_reason  why the item was cancelled (e.g. "out of stock")
     *   food_cost       the computed ingredient cost of this line
     *
     * All additive; existing orders/items keep their current values.
     */
    public function up(): void
    {
        Schema::create('kitchen_stations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('business_type')->nullable()->index();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('kitchen_tickets', function (Blueprint $table) {
            $table->id();
            $table->string('kot_number')->unique();
            $table->foreignId('pos_order_id')->constrained('pos_orders')->cascadeOnDelete();
            $table->foreignId('kitchen_station_id')->nullable()->constrained('kitchen_stations')->nullOnDelete();
            $table->enum('status', ['pending', 'preparing', 'ready', 'served', 'cancelled'])->default('pending');
            $table->timestamp('printed_at')->nullable();
            $table->foreignId('printed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('reprinted_count')->default(0);
            $table->timestamp('last_reprinted_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index(['pos_order_id', 'status']);
        });

        Schema::create('kitchen_ticket_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kitchen_ticket_id')->constrained('kitchen_tickets')->cascadeOnDelete();
            $table->foreignId('pos_order_item_id')->nullable()->constrained('pos_order_items')->nullOnDelete();
            $table->string('product_name');
            $table->decimal('quantity', 10, 3)->default(1);
            $table->text('notes')->nullable();
            $table->enum('status', ['pending', 'preparing', 'ready', 'served', 'cancelled'])->default('pending');
            $table->timestamps();

            $table->index('status');
        });

        Schema::table('pos_order_items', function (Blueprint $table) {
            $table->enum('kot_status', ['pending', 'preparing', 'ready', 'served'])->nullable()->after('unit_quantity');
            $table->foreignId('kitchen_ticket_id')->nullable()->constrained('kitchen_tickets')->nullOnDelete()->after('kot_status');
            $table->boolean('is_cancelled')->default(false)->after('kitchen_ticket_id');
            $table->timestamp('cancelled_at')->nullable()->after('is_cancelled');
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete()->after('cancelled_at');
            $table->string('cancellation_reason')->nullable()->after('cancelled_by');
            $table->decimal('food_cost', 12, 2)->default(0)->after('cancellation_reason');

            $table->index('kot_status');
            $table->index('is_cancelled');
        });
    }

    public function down(): void
    {
        Schema::table('pos_order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropConstrainedForeignId('kitchen_ticket_id');
            $table->dropIndex(['kot_status']);
            $table->dropIndex(['is_cancelled']);
            $table->dropColumn(['kot_status', 'is_cancelled', 'cancelled_at', 'cancellation_reason', 'food_cost']);
        });

        Schema::dropIfExists('kitchen_ticket_items');
        Schema::dropIfExists('kitchen_tickets');
        Schema::dropIfExists('kitchen_stations');
    }
};
