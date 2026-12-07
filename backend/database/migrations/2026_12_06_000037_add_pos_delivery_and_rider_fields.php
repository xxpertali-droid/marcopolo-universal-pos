<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Delivery + rider support for the restaurant POS.
     *
     * The `deliveries` table historically linked to the legacy `orders` model;
     * it gains a `pos_order_id` so a delivery can be tracked against the live
     * POS order, plus the delivery-specific fields (destination, charges,
     * source, recipient). The `riders` table becomes a standalone rider master
     * (a rider may be a login user or an external courier).
     *
     *   deliveries.pos_order_id   the POS order being delivered
     *   deliveries.source         pos | foodpanda | ubereats | online | phone
     *   deliveries.delivery_charge the delivery fee charged to the customer
     *   deliveries.rider_fee      the rider's share of the fee
     *   riders.name               rider display name (external couriers)
     *   riders.business_type      business scoping (a rider may serve one vertical)
     *   riders.is_active          soft on/off for the rider master
     *
     * Compatibility relaxations (so the POS rider master works alongside the
     * legacy rider table):
     *   - riders.user_id / phone / vehicle_number become nullable so a standalone
     *     (external-courier) rider needs no login user.
     *   - riders.status enum gains the dispatch states `available` / `busy`.
     *   - deliveries.rider_id becomes nullable so an external-platform order
     *     (foodpanda/online) needs no in-house rider.
     *
     * All additive to existing data; no column is renamed or repurposed.
     */
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->foreignId('pos_order_id')->nullable()->after('id')->constrained('pos_orders')->nullOnDelete();
            $table->string('source', 30)->nullable()->after('pos_order_id');
            $table->string('customer_name', 150)->nullable()->after('source');
            $table->text('delivery_address')->nullable()->after('customer_name');
            $table->string('delivery_phone', 30)->nullable()->after('delivery_address');
            $table->decimal('delivery_charge', 10, 2)->default(0)->after('delivery_phone');
            $table->decimal('rider_fee', 10, 2)->default(0)->after('delivery_charge');

            $table->index('pos_order_id');
            $table->index('source');
        });

        Schema::table('riders', function (Blueprint $table) {
            $table->string('name')->nullable()->after('id');
            $table->string('business_type')->nullable()->index()->after('name');
            $table->boolean('is_active')->default(true)->after('vehicle_number');

            // Relax the legacy NOT NULL columns so a standalone rider (no login
            // user) can be created for the dispatch master.
            $table->foreignId('user_id')->nullable()->change();
            $table->string('phone')->nullable()->change();
            $table->string('vehicle_number')->nullable()->change();
        });

        // Extend the status enum with the dispatch states used by the POS.
        DB::statement("ALTER TABLE riders MODIFY status ENUM('pending','active','suspended','offline','available','busy') NOT NULL DEFAULT 'pending'");

        // A delivery may have no in-house rider (external-platform order).
        Schema::table('deliveries', function (Blueprint $table) {
            $table->foreignId('rider_id')->nullable()->change();
            // A delivery now links to a POS order OR a legacy order — either may
            // be absent for the other flow.
            $table->foreignId('order_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('riders', function (Blueprint $table) {
            $table->dropIndex(['business_type']);
            $table->dropColumn(['name', 'business_type', 'is_active']);
        });

        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pos_order_id');
            $table->dropIndex(['source']);
            $table->dropColumn([
                'source', 'customer_name', 'delivery_address',
                'delivery_phone', 'delivery_charge', 'rider_fee',
            ]);
        });
    }
};
