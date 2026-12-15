<?php

namespace App\Console\Commands;

use App\Services\ProductCatalogRepairService;
use Illuminate\Console\Command;

class RepairProducts extends Command
{
    protected $signature = 'products:repair {type? : A single business type (e.g. garments). Omit to repair all 11.}';

    protected $description = 'Safely bring each vertical\'s live catalog in line with its canonical catalog. Never deletes products, sales, history or customer records; preserves product IDs, SKUs and barcodes. Idempotent.';

    public function handle(ProductCatalogRepairService $service): int
    {
        $report = $service->repair($this->argument('type'));

        $headers = ['Vertical', 'Status', 'Created', 'Updated', 'Repurposed', 'Preserved', 'Final products', 'Final cats', 'Units set'];
        $rows = array_map(function ($r) {
            if (($r['status'] ?? null) === 'ERROR') {
                return [$r['type'], 'ERROR', '—', '—', '—', '—', '—', '—', '—'];
            }

            return [
                $r['type'],
                $r['status'],
                $r['created'],
                $r['updated'],
                $r['repurposed'],
                $r['preserved'],
                $r['final_products'],
                $r['final_categories'],
                $r['units_assigned'],
            ];
        }, $report);

        $this->table($headers, $rows);

        $errors = collect($report)->where('status', 'ERROR');
        if ($errors->isNotEmpty()) {
            foreach ($errors as $e) {
                $this->error("{$e['type']}: {$e['error']}");
            }
            return self::FAILURE;
        }

        $this->line('');
        $this->info('Repair complete. No product, sale, stock-history or customer record was deleted.');

        return self::SUCCESS;
    }
}
