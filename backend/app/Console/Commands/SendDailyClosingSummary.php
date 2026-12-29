<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\Expense;
use App\Models\PosOrder;
use App\Models\Setting;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Daily closing summary (Asia/Karachi, scheduled at end of day).
 *
 * Aggregates today's real business activity for the active business type and
 * sends admins one notification with the day's figures:
 *   - paid orders count + revenue
 *   - revenue by payment method
 *   - expenses
 *   - net (revenue - expenses)
 *   - per-branch revenue breakdown (when branches exist)
 *
 * Idempotent per day (dedupe key includes the date) so re-running never spams.
 */
class SendDailyClosingSummary extends Command
{
    protected $signature = 'closing:daily {--date= : YYYY-MM-DD date to summarise (default today)}';

    protected $description = 'Send the daily closing summary to admins';

    public function handle(): int
    {
        if (Setting::value('business_type') === null) {
            $this->info('No business type configured — nothing to summarise.');

            return self::SUCCESS;
        }

        $date = $this->option('date')
            ? \Illuminate\Support\Carbon::parse((string) $this->option('date'))->startOfDay()
            : now()->startOfDay();
        $dayStart = $date->copy();
        $dayEnd = $date->copy()->endOfDay();

        $orders = PosOrder::inActiveBusiness()
            ->where('status', 'paid')
            ->whereBetween('created_at', [$dayStart, $dayEnd]);

        $revenue = round((float) (clone $orders)->sum('total'), 2);
        $orderCount = (int) (clone $orders)->count();

        $byMethod = (clone $orders)
            ->selectRaw('COALESCE(payment_method, "unknown") as method, COUNT(*) as cnt, SUM(total) as amount')
            ->groupBy('payment_method')
            ->get()
            ->mapWithKeys(fn ($r) => [$r->method => ['count' => (int) $r->cnt, 'amount' => round((float) $r->amount, 2)]]);

        $expenses = round((float) Expense::inActiveBusiness()
            ->whereBetween('expense_date', [$dayStart->toDateString(), $dayEnd->toDateString()])
            ->sum('amount'), 2);

        $net = round($revenue - $expenses, 2);

        $branchRows = DB::table('pos_orders')
            ->join('branches', 'branches.id', '=', 'pos_orders.branch_id')
            ->where('pos_orders.status', 'paid')
            ->whereBetween('pos_orders.created_at', [$dayStart, $dayEnd])
            ->whereIn('pos_orders.id', (clone $orders)->select('pos_orders.id'))
            ->groupBy('branches.id', 'branches.name')
            ->selectRaw('branches.id as branch_id, branches.name, COUNT(*) as cnt, SUM(pos_orders.total) as amount')
            ->get()
            ->map(fn ($r) => [
                'branch_id' => $r->branch_id,
                'branch' => $r->name,
                'orders' => (int) $r->cnt,
                'revenue' => round((float) $r->amount, 2),
            ])
            ->values();

        $summary = [
            'date' => $dayStart->toDateString(),
            'orders_count' => $orderCount,
            'revenue' => $revenue,
            'expenses' => $expenses,
            'net' => $net,
            'by_method' => $byMethod->all(),
            'by_branch' => $branchRows->all(),
        ];

        $methodText = $byMethod->map(fn ($m, $k) => "{$k}: " . number_format($m['amount'], 2))->implode(' · ');
        $message = "Orders {$orderCount} · Revenue " . number_format($revenue, 2)
            . ' · Expenses ' . number_format($expenses, 2)
            . ' · Net ' . number_format($net, 2)
            . ($methodText !== '' ? " · {$methodText}" : '');

        $sent = NotificationService::notifyAdmins(
            'system',
            'Daily closing summary',
            $message,
            $summary + ['target_url' => '/admin/sales-reports'],
            'normal',
            null,
            'daily-closing-' . $dayStart->toDateString(),
        );

        $this->info("Daily closing summary sent to {$sent} admin(s): {$message}");

        return self::SUCCESS;
    }
}
