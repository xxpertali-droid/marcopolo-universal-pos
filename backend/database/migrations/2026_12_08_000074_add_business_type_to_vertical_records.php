<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tag restaurant reservations, held orders, quotations and catering events with
 * the business type they belong to, and backfill legacy NULL rows so lists,
 * reports and dashboards can filter by the active type (no cross-type leakage).
 * Additive and reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['restaurant_reservations', 'held_orders', 'quotations', 'catering_events'] as $table) {
            if (! Schema::hasColumn($table, 'business_type')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->string('business_type')->nullable()->after('id')->index();
                });
            }
        }

        // Backfill each table from the business_type of its line items' products.
        // Reservations carry no products — they are restaurant-only, so 'restaurant'.
        $this->backfillFromItems('held_orders', 'items');
        $this->backfillFromItems('quotations', 'items');
        $this->backfillFromItems('catering_events', 'menu');

        DB::table('restaurant_reservations')->whereNull('business_type')->update(['business_type' => 'restaurant']);
    }

    private function backfillFromItems(string $table, string $column): void
    {
        $rows = DB::table($table)->whereNull('business_type')->get(['id', $column]);
        $rows = $rows->filter(fn ($r) => ! empty($r->{$column}));

        $productTypes = DB::table('products')->pluck('business_type', 'id');
        $byType = [];

        foreach ($rows as $row) {
            $items = json_decode($row->{$column}, true) ?: [];
            foreach ($items as $item) {
                $pid = $item['product_id'] ?? null;
                $type = $pid !== null ? ($productTypes[$pid] ?? null) : null;
                if (! empty($type)) {
                    $byType[$row->id] = $type;
                    break;
                }
            }
        }

        foreach ($byType as $id => $type) {
            DB::table($table)->where('id', $id)->update(['business_type' => $type]);
        }
    }

    public function down(): void
    {
        foreach (['restaurant_reservations', 'held_orders', 'quotations', 'catering_events'] as $table) {
            if (Schema::hasColumn($table, 'business_type')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('business_type');
                });
            }
        }
    }
};
