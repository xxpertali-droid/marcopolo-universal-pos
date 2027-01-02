<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\RecurringInvoiceService;
use Illuminate\Console\Command;

/**
 * Generate invoices for due recurring schedules (GENERAL vertical).
 *
 * Idempotent: a schedule only generates once per period (its next_run_date is
 * advanced after a successful generation), so running it frequently never
 * double-bills a customer. A failed generation is logged and skipped so one
 * bad schedule cannot block the rest.
 */
class GenerateRecurringInvoices extends Command
{
    protected $signature = 'recurring:run';

    protected $description = 'Generate invoices for due recurring schedules';

    public function handle(): int
    {
        $businessType = Setting::value('business_type');
        if ($businessType === null) {
            $this->info('No business type configured — nothing to generate.');

            return self::SUCCESS;
        }

        $count = app(RecurringInvoiceService::class)->runDue($businessType);

        $this->info("Generated {$count} recurring invoice(s).");

        return self::SUCCESS;
    }
}
