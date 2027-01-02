<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * System Reset (Platform Administration → System Management).
 *
 * Restricted to the Super Owner. Three cumulative scopes:
 *   - transactions : operational records only (sales, purchases, payments,
 *                    expenses, stock movements, cash registers, orders…).
 *                    Products, categories, users, roles and settings survive.
 *   - business     : transactions + catalog & contacts (products, categories,
 *                    customers, suppliers, inventory, related transactions).
 *                    The Super Owner account and core settings survive.
 *   - complete     : every business record including operational config and
 *                    resources. Only platform infrastructure survives
 *                    (Super Owner account, core config, database structure,
 *                    auth, security, backup config).
 *
 * Deliberately conservative: only tables explicitly classified below are
 * cleared. Anything not classified is left untouched rather than risk
 * deleting configuration the platform needs to keep running.
 */
class SystemResetService
{
    public const VALID_SCOPES = ['transactions', 'business', 'complete'];

    /**
     * Platform infrastructure + reference configuration. Never deleted.
     *
     * @var string[]
     */
    private const PRESERVE = [
        // Structure / framework
        'migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches',
        'failed_jobs', 'password_reset_tokens', 'personal_access_tokens',
        // Safety & history
        'audit_logs', 'backups', 'invoice_sequences',
        // Accounts / auth (never removed by any scope)
        'users', 'settings',
    ];

    /**
     * Operational records deleted by every scope.
     *
     * @var string[]
     */
    private const TRANSACTIONS = [
        // Sales / POS / kitchen
        'pos_orders', 'pos_order_items', 'pos_order_item_modifiers', 'pos_order_deals',
        'orders', 'order_items', 'held_orders',
        'cake_orders', 'cake_order_payments',
        'kitchen_tickets', 'kitchen_ticket_items',
        // Purchasing / returns / quotes
        'purchases', 'purchase_items', 'supplier_returns', 'supplier_return_items',
        'quotations',
        // Finance
        'payments', 'cheques', 'expenses', 'journal_entries', 'journal_entry_lines',
        'account_transactions', 'customer_ledger_entries', 'supplier_ledger_entries',
        'customer_loyalty_ledger', 'commissions', 'installment_plans', 'installment_payments',
        'cash_registers', 'cash_register_entries',
        // Inventory movement
        'inventory', 'product_batches', 'product_serials', 'stock_adjustments',
        'stock_adjustment_items', 'stock_counts', 'stock_count_items', 'stock_transfers',
        'branch_stock', 'wastages',
        'deliveries', 'delivery_challans', 'delivery_challan_items',
        'production_plans', 'production_plan_items', 'production_batches',
        // Vertical operational records
        'hotel_folios', 'hotel_folio_items', 'hotel_reservations', 'hotel_housekeeping_tasks',
        'catering_enquiries', 'catering_events', 'catering_deliveries', 'catering_payments',
        'catering_equipment_issues', 'catering_staff_assignments',
        'prescriptions', 'controlled_drug_entries',
        'repair_jobs', 'repair_job_parts',
        'tailoring_orders', 'garments_exchanges',
        'warranties', 'gift_vouchers',
        // HR / notifications
        'attendance_records', 'user_notifications',
    ];

    /**
     * Catalog + contacts, additionally deleted by the business and complete scopes.
     *
     * @var string[]
     */
    private const BUSINESS = [
        'products', 'categories', 'product_variants', 'product_modifier_group',
        'modifier_groups', 'modifier_options',
        'menu_items', 'menu_categories', 'restaurant_categories', 'restaurant_category',
        'customers', 'suppliers', 'riders', 'salesmen',
        'recipes', 'recipe_ingredients',
        'deals', 'deal_items', 'promotions',
        'customer_groups', 'supplier_groups',
        'product_units', 'addresses', 'bakery_discount_rules',
    ];

    /**
     * Operational config/resources, deleted only by the complete scope.
     *
     * @var string[]
     */
    private const COMPLETE_ONLY = [
        'branches', 'routes', 'delivery_settings', 'delivery_zones',
        'restaurants', 'kitchen_stations', 'restaurant_tables',
        'hotel_rooms', 'hotel_guests', 'doctors',
        'catering_equipment', 'catering_menu_templates',
        'registers', 'payment_methods', 'expense_categories',
        'fiscal_periods', 'units', 'brands',
    ];

    /**
     * Record counts per scope, plus a total, for the reset preview screen.
     *
     * Flat shape matching the frontend contract:
     *   { transactions: {table: count}, business: {...}, complete: {...}, total: N }
     */
    public function preview(): array
    {
        $out = [];
        $total = 0;
        foreach (self::VALID_SCOPES as $scope) {
            $tables = $this->tablesFor($scope);
            $counts = [];
            $sum = 0;
            foreach ($tables as $table) {
                $n = (int) DB::table($table)->count();
                if ($n > 0) {
                    $counts[$table] = $n;
                }
                $sum += $n;
            }
            $out[$scope] = $counts;
            $total += $sum;
        }
        return array_merge($out, ['total' => $total]);
    }

    /**
     * Execute a reset for the given scope. Wrap in a transaction and lift FK
     * checks so deletion order never hits a constraint. Returns a summary.
     *
     * @throws \InvalidArgumentException
     */
    public function reset(string $scope, ?int $userId = null): array
    {
        if (! in_array($scope, self::VALID_SCOPES, true)) {
            throw new \InvalidArgumentException('Invalid reset scope.');
        }

        $tables = $this->tablesFor($scope);
        $deleted = 0;

        DB::beginTransaction();
        try {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            foreach ($tables as $table) {
                $deleted += DB::table($table)->delete();
            }
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
            DB::commit();
        } catch (\Throwable $e) {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
            DB::rollBack();
            throw $e;
        }

        app(AuditService::class)->log(
            'system.reset',
            $userId,
            ['scope' => $scope, 'tables' => count($tables), 'records' => $deleted],
            'System reset executed (scope: '.$scope.')'
        );

        return ['scope' => $scope, 'tables' => count($tables), 'records' => $deleted];
    }

    /**
     * The tables cleared by a given scope (cumulative).
     */
    private function tablesFor(string $scope): array
    {
        $tables = self::TRANSACTIONS;
        if ($scope === 'business' || $scope === 'complete') {
            $tables = array_merge($tables, self::BUSINESS);
        }
        if ($scope === 'complete') {
            $tables = array_merge($tables, self::COMPLETE_ONLY);
        }
        return $tables;
    }
}
