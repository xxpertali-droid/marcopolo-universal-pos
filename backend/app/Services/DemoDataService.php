<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Deletes ONLY demo records (identified by the DemoDataSeeder markers) so a
 * Reset Demo Data action can never touch genuine business data.
 */
class DemoDataService
{
    public function reset(): array
    {
        $counts = [];

        DB::transaction(function () use (&$counts) {
            $demoOrderIds = DB::table('pos_orders')->where('client_ref', 'LIKE', 'DEMO-%')->pluck('id');
            $counts['pos_order_items'] = DB::table('pos_order_items')->whereIn('pos_order_id', $demoOrderIds)->delete();
            $counts['pos_orders'] = DB::table('pos_orders')->where('client_ref', 'LIKE', 'DEMO-%')->delete();

            $counts['stock_adjustments'] = DB::table('stock_adjustments')->where('reason', 'LIKE', 'DEMO-%')->delete();
            $counts['stock_transfers'] = DB::table('stock_transfers')->where('notes', 'LIKE', 'DEMO-%')->delete();

            $counts['customer_ledger'] = DB::table('customer_ledger_entries')->where('reference', 'LIKE', 'DEMO-%')->delete();
            $counts['supplier_ledger'] = DB::table('supplier_ledger_entries')->where('reference', 'LIKE', 'DEMO-%')->delete();

            $counts['purchases'] = DB::table('purchases')->where('reference', 'LIKE', 'DEMO-%')->delete();
            $counts['expenses'] = DB::table('expenses')->where('reference', 'LIKE', 'DEMO-%')->delete();

            $demoUserIds = DB::table('users')->where('email', 'LIKE', '%@demo.marcopolo.test')->pluck('id');
            $counts['cash_registers'] = DB::table('cash_registers')->whereIn('user_id', $demoUserIds)->delete();

            $counts['products'] = DB::table('products')->where('sku', 'LIKE', 'DEMO-%')->delete();

            $counts['customers'] = DB::table('customers')->where('email', 'LIKE', '%@demo.marcopolo.test')->delete();
            $counts['suppliers'] = DB::table('suppliers')->where('email', 'LIKE', '%@demo.marcopolo.test')->delete();
            $counts['users'] = DB::table('users')->where('email', 'LIKE', '%@demo.marcopolo.test')->delete();

            // Device Hub demo fleet — keyed by the DEMO- identifier prefix.
            $counts['device_activity_logs'] = DB::table('device_activity_logs')
                ->whereIn('device_id', function ($q) {
                    $q->select('id')->from('devices')->where('identifier', 'LIKE', 'DEMO-%');
                })->delete();
            $counts['devices'] = DB::table('devices')->where('identifier', 'LIKE', 'DEMO-%')->delete();

            // Reset the demo-seeded flag through the model so the settings cache
            // and the in-request memo are invalidated (a raw DB delete would
            // leave them stale).
            Setting::forget('demo_seeded');
        });

        return $counts;
    }
}
