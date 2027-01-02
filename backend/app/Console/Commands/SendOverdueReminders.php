<?php

namespace App\Console\Commands;

use App\Models\Customer;
use App\Models\InstallmentPlan;
use App\Models\Setting;
use App\Models\Supplier;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * Periodic overdue-payment reminders. Walks the active business's customers
 * (credit due days lapsed while a balance remains) and suppliers (payable
 * outstanding), and notifies admins once per subject (deduped) so the alert
 * does not spam. Idempotent — safe to run hourly; notifications dedupe by key.
 */
class SendOverdueReminders extends Command
{
    protected $signature = 'reminders:overdue';

    protected $description = 'Send overdue customer/supplier payment reminders to admins';

    public function handle(): int
    {
        if (Setting::value('business_type') === null) {
            $this->info('No business type configured — nothing to remind.');

            return self::SUCCESS;
        }

        $sent = 0;

        // Customers: balance outstanding and credit_due_days has lapsed since
        // their last charge (ledger 'sale'). Notify once per customer.
        $customers = Customer::inActiveBusiness()
            ->where('balance', '>', 0)
            ->whereNotNull('credit_due_days')
            ->where('credit_due_days', '>', 0)
            ->get();

        foreach ($customers as $customer) {
            $lastCharge = $customer->ledgerEntries()
                ->where('type', 'sale')
                ->latest('id')
                ->first();
            if (! $lastCharge) {
                continue;
            }
            $dueDate = $lastCharge->created_at->copy()->addDays((int) $customer->credit_due_days);
            if (now()->lt($dueDate)) {
                continue;
            }

            $sent += NotificationService::notifyAdmins(
                'payment',
                'Overdue customer payment',
                "{$customer->name} · " . number_format((float) $customer->balance, 2) . " overdue since {$dueDate->toDateString()}",
                [
                    'customer_id' => $customer->id,
                    'balance' => (float) $customer->balance,
                    'target_url' => '/admin/customer-udhaar',
                ],
                'high',
                null,
                'overdue-customer-' . $customer->id . '-' . $dueDate->toDateString(),
            );
        }

        // Suppliers with an outstanding payable and no recent payment: notify
        // once per supplier per day.
        $suppliers = Supplier::inActiveBusiness()->where('payable', '>', 0)->get();
        foreach ($suppliers as $supplier) {
            $sent += NotificationService::notifyAdmins(
                'payment',
                'Supplier payment outstanding',
                "{$supplier->name} · " . number_format((float) $supplier->payable, 2) . ' payable',
                [
                    'supplier_id' => $supplier->id,
                    'payable' => (float) $supplier->payable,
                    'target_url' => '/admin/supplier-payables',
                ],
                'normal',
                null,
                'overdue-supplier-' . $supplier->id . '-' . now()->toDateString(),
            );
        }

        $this->info("Overdue reminders sent: {$sent}");

        return self::SUCCESS;
    }
}
