<?php

namespace App\Console\Commands;

use App\Services\DemoDataService;
use Illuminate\Console\Command;

class ResetDemoData extends Command
{
    protected $signature = 'demo:reset';

    protected $description = 'Remove all demo data (genuine business data is never touched)';

    public function handle(DemoDataService $service): int
    {
        $counts = $service->reset();

        $this->info('Demo data removed. Counts: '.json_encode($counts));

        return self::SUCCESS;
    }
}
