<?php

namespace App\Console\Commands;

use App\Models\InstallmentPlan;
use App\Models\ProductBatch;
use App\Models\Setting;
use App\Models\Warranty;
use App\Services\NotificationService;
use Illuminate\Console\Command;

/**
 * Periodic vertical alerts that no single model event fires:
 *  - expiring product batches (near-expiry) — admins are reminded once per lot;
 *  - warranties expiring soon — admins are reminded once per warranty;
 *  - installment plans with an overdue schedule — once per plan.
 *
 * All queries are scoped to the active business type so no cross-vertical data
 * leaks into notifications. Idempotent — dedupe keys suppress repeats.
 */
class SendVerticalAlerts extends Command
{
    protected $signature = 'alerts:vertical {--days=30 : Near-expiry window in days}';

    protected $description = 'Send near-expiry batch, warranty and overdue-installment alerts to admins';

    public function handle(): int
    {
        // Without a configured business type there is no vertical to alert
        // about; skip so a fresh install never gets cross-vertical noise.
        if (Setting::value('business_type') === null) {
            $this->info('No business type configured — nothing to alert.');

            return self::SUCCESS;
        }

        $days = max(1, (int) $this->option('days'));
        $today = now()->startOfDay();
        $cutoff = $today->copy()->addDays($days)->endOfDay();
        $sent = 0;

        // Expiry alerts are a module: only verticals that enable `expiry_alerts`
        // (medical / grocery) — or that track lots via `batches` — get them.
        $expiryEnabled = \App\Support\BusinessType::activeModuleEnabled('expiry_alerts')
            || \App\Support\BusinessType::activeModuleEnabled('batches');

        // Near-expiry batches (exclude recalled lots; they are already quarantined).
        $batches = $expiryEnabled
            ? ProductBatch::with('product:id,name,sku')
                ->where('quantity', '>', 0)
                ->whereNull('recalled_at')
                ->whereNotNull('expiry_date')
                ->where('expiry_date', '<=', $cutoff)
                ->whereHas('product', fn ($q) => $q->where(Setting::activeBusinessScope()))
                ->get()
            : collect();

        foreach ($batches as $batch) {
            if (! $batch->product) {
                continue;
            }
            $sent += NotificationService::notifyAdmins(
                'expiry',
                'Batch expiring soon',
                "{$batch->product->name} lot " . ($batch->batch_number ?? '#'.$batch->id)
                    . ' expires ' . $batch->expiry_date->toDateString() . " · {$batch->quantity} in stock",
                [
                    'product_id' => $batch->product->id,
                    'batch_id' => $batch->id,
                    'expiry_date' => $batch->expiry_date->toDateString(),
                    'target_url' => '/admin/medical',
                ],
                'high',
                null,
                'batch-expiry-' . $batch->id . '-' . $batch->expiry_date->toDateString(),
            );
        }

        // Warranties expiring soon (active only).
        $warranties = Warranty::with('product:id,name')
            ->where('status', Warranty::ACTIVE)
            ->whereNotNull('end_date')
            ->where('end_date', '<=', $cutoff)
            ->where(fn ($q) => $q->whereNull('business_type')->orWhere('business_type', Setting::activeBusinessType()))
            ->get();

        foreach ($warranties as $w) {
            $sent += NotificationService::notifyAdmins(
                'expiry',
                'Warranty expiring soon',
                ($w->product?->name ?? 'Product') . ' warranty expires ' . $w->end_date->toDateString(),
                [
                    'warranty_id' => $w->id,
                    'end_date' => $w->end_date->toDateString(),
                    'target_url' => '/admin/electronics',
                ],
                'normal',
                null,
                'warranty-expiry-' . $w->id . '-' . $w->end_date->toDateString(),
            );
        }

        // Overdue installment plans (active with a due date in the past).
        $plans = InstallmentPlan::where('status', InstallmentPlan::ACTIVE)
            ->whereNotNull('next_due_date')
            ->where('next_due_date', '<', $today)
            ->where(fn ($q) => $q->whereNull('business_type')->orWhere('business_type', Setting::activeBusinessType()))
            ->get();

        foreach ($plans as $plan) {
            $sent += NotificationService::notifyAdmins(
                'payment',
                'Installment overdue',
                ($plan->customer_name ?? 'Customer') . ' · plan ' . $plan->plan_number . ' due ' . $plan->next_due_date->toDateString(),
                [
                    'installment_plan_id' => $plan->id,
                    'target_url' => '/admin/electronics',
                ],
                'high',
                null,
                'installment-overdue-' . $plan->id . '-' . $plan->next_due_date->toDateString(),
            );
        }

        $this->info("Vertical alerts sent: {$sent}");

        return self::SUCCESS;
    }
}
