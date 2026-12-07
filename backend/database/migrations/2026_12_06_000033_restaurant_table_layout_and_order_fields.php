<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Restaurant table layout + restaurant fields on the POS order.
     *
     * 1. `restaurant_tables` gains a visual-layout position and a section label,
     *    and the status enum is extended with `bill_printed` (the bill has been
     *    printed; the table is awaiting payment before being freed).
     * 2. `pos_orders` gains the restaurant-specific fields that make one order
     *    record serve a dine-in / takeaway / delivery flow:
     *      order_type          dine_in | takeaway | delivery
     *      restaurant_table_id the table the party is seated at (dine-in)
     *      waiter_id           the waiter serving the table
     *      guests_count        number of guests (dine-in)
     *      service_charge      the applied service charge amount
     *      service_charge_rate the configured service-charge percent at sale time
     *      delivery_charge     the applied delivery charge (delivery)
     *      delivery_address    the delivery destination (delivery)
     *      delivery_phone      contact phone for the delivery
     *      delivery_customer_name  the recipient name (may differ from customer)
     *      delivery_source     pos | foodpanda | ubereats | online | phone
     *      delivery_note       instructions for the rider/kitchen
     *      food_cost           the computed recipe cost of the whole order
     *      kot_printed_at/by   when the kitchen ticket was last printed (KOT)
     *
     * All additive. No existing column is renamed or repurposed.
     */
    public function up(): void
    {
        Schema::table('restaurant_tables', function (Blueprint $table) {
            $table->string('section')->nullable()->after('floor');
            $table->unsignedSmallInteger('position_x')->nullable()->after('section');
            $table->unsignedSmallInteger('position_y')->nullable()->after('position_x');
        });

        // Extend the status enum with `bill_printed`. Done with a raw statement
        // because MySQL ENUM MODIFY is not reliably expressed through the
        // schema builder (and the column must keep its default).
        DB::statement("ALTER TABLE restaurant_tables MODIFY status ENUM('available','occupied','reserved','cleaning','bill_printed') NOT NULL DEFAULT 'available'");

        // `merged` marks an order whose lines were moved onto another order
        // (table merge). Additive — existing statuses are unchanged.
        DB::statement("ALTER TABLE pos_orders MODIFY status ENUM('paid','pending','refunded','voided','merged') NOT NULL DEFAULT 'paid'");

        Schema::table('pos_orders', function (Blueprint $table) {
            $table->enum('order_type', ['dine_in', 'takeaway', 'delivery'])->default('dine_in')->after('status');
            $table->foreignId('restaurant_table_id')->nullable()->constrained('restaurant_tables')->nullOnDelete()->after('order_type');
            $table->foreignId('waiter_id')->nullable()->constrained('users')->nullOnDelete()->after('restaurant_table_id');
            $table->unsignedSmallInteger('guests_count')->nullable()->after('waiter_id');
            $table->decimal('service_charge', 10, 2)->default(0)->after('guests_count');
            $table->decimal('service_charge_rate', 5, 2)->default(0)->after('service_charge');
            $table->decimal('delivery_charge', 10, 2)->default(0)->after('service_charge_rate');
            $table->text('delivery_address')->nullable()->after('delivery_charge');
            $table->string('delivery_phone', 30)->nullable()->after('delivery_address');
            $table->string('delivery_customer_name', 150)->nullable()->after('delivery_phone');
            $table->string('delivery_source', 30)->nullable()->after('delivery_customer_name');
            $table->text('delivery_note')->nullable()->after('delivery_source');
            $table->decimal('food_cost', 12, 2)->default(0)->after('delivery_note');
            $table->timestamp('kot_printed_at')->nullable()->after('food_cost');
            $table->foreignId('kot_printed_by')->nullable()->constrained('users')->nullOnDelete()->after('kot_printed_at');

            $table->index('order_type');
            $table->index('restaurant_table_id');
            $table->index('waiter_id');
        });
    }

    public function down(): void
    {
        Schema::table('pos_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('kot_printed_by');
            $table->dropConstrainedForeignId('waiter_id');
            $table->dropConstrainedForeignId('restaurant_table_id');
            $table->dropIndex(['order_type']);
            $table->dropIndex(['restaurant_table_id']);
            $table->dropIndex(['waiter_id']);
            $table->dropColumn([
                'order_type', 'guests_count', 'service_charge', 'service_charge_rate',
                'delivery_charge', 'delivery_address', 'delivery_phone',
                'delivery_customer_name', 'delivery_source', 'delivery_note',
                'food_cost', 'kot_printed_at',
            ]);
        });

        DB::statement("ALTER TABLE pos_orders MODIFY status ENUM('paid','pending','refunded','voided') NOT NULL DEFAULT 'paid'");
        DB::statement("ALTER TABLE restaurant_tables MODIFY status ENUM('available','occupied','reserved','cleaning') NOT NULL DEFAULT 'available'");

        Schema::table('restaurant_tables', function (Blueprint $table) {
            $table->dropColumn(['section', 'position_x', 'position_y']);
        });
    }
};
