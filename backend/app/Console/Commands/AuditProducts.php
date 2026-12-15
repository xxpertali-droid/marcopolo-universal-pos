<?php

namespace App\Console\Commands;

use App\Services\ProductCatalogRepairService;
use Illuminate\Console\Command;

class AuditProducts extends Command
{
    protected $signature = 'products:audit {type? : A single business type (e.g. garments). Omit to audit all 11.}';

    protected $description = 'Compare each vertical\'s live catalog against its canonical product catalog and report mismatches (read-only).';

    public function handle(ProductCatalogRepairService $service): int
    {
        $report = $service->audit($this->argument('type'));

        if ($report === []) {
            $this->warn('No business types to audit.');
            return self::SUCCESS;
        }

        $headers = ['Vertical', 'Status', 'Cat (catalog/db)', 'Prod (catalog/db)', 'Matched', 'Missing', 'Stale demo', 'Referenced', 'Units set'];
        $rows = array_map(fn ($r) => [
            $r['type'],
            $r['status'],
            ($r['catalog_categories'] ?? '—').' / '.$r['db_categories'],
            ($r['catalog_products'] ?? '—').' / '.$r['db_products'],
            $r['matched'],
            $r['missing'],
            $r['stale_demo'],
            $r['referenced'],
            $r['units_assigned'],
        ], $report);

        $this->table($headers, $rows);

        $ok = collect($report)->where('status', 'OK')->count();
        $need = collect($report)->where('status', 'NEEDS_REPAIR')->count();
        $this->line('');
        $this->info("{$ok} vertical(s) already correct, {$need} need repair.");

        return $need > 0 ? self::FAILURE : self::SUCCESS;
    }
}
