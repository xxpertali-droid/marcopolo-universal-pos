<?php

namespace App\Console\Commands;

use App\Services\ProductCatalogRepairService;
use Illuminate\Console\Command;

/**
 * Correct the demo product catalog in place, per business type, WITHOUT wiping.
 *
 * Superseded by `products:repair`, which performs the same non-destructive
 * correction through {@see ProductCatalogRepairService}. This command is kept
 * as a thin backward-compatible alias so existing scripts/CI keep working.
 *
 * Run: php artisan demo:refresh-catalog
 */
class RefreshDemoCatalog extends Command
{
    protected $signature = 'demo:refresh-catalog';

    protected $description = 'Correct existing DEMO-* products/categories to each vertical\'s real catalog (non-destructive).';

    public function handle(ProductCatalogRepairService $service): int
    {
        $report = $service->repair();

        $created = array_sum(array_column($report, 'created'));
        $updated = array_sum(array_column($report, 'updated'));
        $repurposed = array_sum(array_column($report, 'repurposed'));
        $preserved = array_sum(array_column($report, 'preserved'));

        $this->info("Demo catalog corrected across ".count($report)." verticals: {$created} created, {$updated} updated, {$repurposed} repurposed, {$preserved} preserved (no data deleted).");

        return 0;
    }
}
