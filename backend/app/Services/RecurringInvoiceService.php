<?php

namespace App\Services;

use App\Models\PosOrder;
use App\Models\RecurringInvoice;
use App\Models\Setting;
use Illuminate\Support\Facades\Log;

/**
 * Generates invoices from due recurring schedules (GENERAL vertical).
 *
 * The scheduler (`recurring:run`) calls runDue() which walks every active,
 * due schedule and produces a real POS order (invoice) via the shared
 * SaleFromItemsService, then advances the schedule's next_run_date. A service
 * line (no product, or a non-inventory service) never deducts physical stock;
 * only a line that references a tracked product does.
 */
class RecurringInvoiceService
{
    public function __construct(private SaleFromItemsService $sales)
    {
    }

    /**
     * Generate an invoice for one due schedule and advance it.
     */
    public function generate(RecurringInvoice $recurring, array $options = []): PosOrder
    {
        if (! $recurring->isDue()) {
            throw new \RuntimeException("Recurring invoice {$recurring->invoice_number} is not due.");
        }

        $order = $this->sales->create(
            $this->lines($recurring),
            [
                'payment_method' => $recurring->payment_method,
                'customer_id' => $recurring->customer_id,
                'user_id' => $options['user_id'] ?? null,
                'created_by' => $recurring->created_by,
                'branch_id' => $options['branch_id'] ?? null,
                'business_type' => $recurring->business_type ?? Setting::activeBusinessType(),
                'source' => 'Recurring '.$recurring->invoice_number,
            ]
        );

        $recurring->update([
            'last_generated_at' => now(),
            'next_run_date' => $recurring->computeNextDate($recurring->next_run_date),
        ]);

        // Auto-deactivate when the schedule has run past its end date.
        if ($recurring->end_date && now()->startOfDay()->gt($recurring->end_date)) {
            $recurring->update(['status' => 'paused']);
        }

        return $order;
    }

    /**
     * Generate an invoice for every due schedule. Returns the number generated.
     */
    public function runDue(?string $businessType = null): int
    {
        $query = RecurringInvoice::where('status', 'active')->where('auto_generate', true);

        if ($businessType) {
            $query->where(function ($q) use ($businessType) {
                $q->whereNull('business_type')->orWhere('business_type', $businessType);
            });
        }

        $due = $query->get()->filter(fn (RecurringInvoice $r) => $r->isDue());
        $count = 0;

        foreach ($due as $recurring) {
            try {
                $this->generate($recurring);
                $count++;
            } catch (\Throwable $e) {
                Log::error("Recurring invoice {$recurring->invoice_number} generation failed: {$e->getMessage()}");
            }
        }

        return $count;
    }

    /**
     * The normalized invoice lines for a recurring schedule.
     */
    private function lines(RecurringInvoice $recurring): array
    {
        $lines = [];
        foreach ($recurring->items ?? [] as $item) {
            $lines[] = [
                'product_id' => $item['product_id'] ?? null,
                'title' => $item['title'] ?? $item['name'] ?? null,
                'quantity' => $item['quantity'] ?? 1,
                'unit_price' => $item['unit_price'] ?? 0,
            ];
        }

        return $lines;
    }
}
