<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Database\Seeders\Demo\DemoEnrichmentSeeder;
use Illuminate\Console\Command;

class EnrichDemoData extends Command
{
    protected $signature = 'demo:enrich {--only= : Comma-separated sections (accounts,ingredients,verticals,expansion,images,avatars,branch_stock)}';

    protected $description = 'Additively enrich all business verticals with demo accounts, ingredients/recipes, services/packages, images, role avatars and operational data (never wipes data)';

    public function handle(): int
    {
        $only = null;
        if ($this->option('only')) {
            $only = array_map('trim', explode(',', (string) $this->option('only')));
            $invalid = array_diff($only, DemoEnrichmentSeeder::SECTIONS);
            if ($invalid) {
                $this->error('Unknown section(s): '.implode(', ', $invalid));

                return self::FAILURE;
            }
        }

        $this->info('Running additive demo enrichment (no data is deleted)...');
        $summary = (new DemoEnrichmentSeeder)->run($only);
        $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->info('Demo enrichment complete.');

        return self::SUCCESS;
    }
}
