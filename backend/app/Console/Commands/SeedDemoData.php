<?php

namespace App\Console\Commands;

use Database\Seeders\DemoDataSeeder;
use Illuminate\Console\Command;

class SeedDemoData extends Command
{
    protected $signature = 'demo:seed';

    protected $description = 'Seed the application with comprehensive Pakistani demo data';

    public function handle(): int
    {
        $this->call(DemoDataSeeder::class);

        $this->info('Demo data seeded successfully.');

        return self::SUCCESS;
    }
}
