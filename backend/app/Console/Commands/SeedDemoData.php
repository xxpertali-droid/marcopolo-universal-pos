<?php

namespace App\Console\Commands;

use Database\Seeders\BusinessTypeDemoSeeder;
use Database\Seeders\SuperOwnerSeeder;
use Illuminate\Console\Command;
use App\Support\BusinessType;

class SeedDemoData extends Command
{
    protected $signature = 'demo:seed {type? : The business type to stand up (retail, grocery, restaurant, bakery, ...)} {--all : Seed an independent demo business for every business type}';

    protected $description = 'Wipe business data and seed a fresh, fully-tagged dataset for a business type (or all types)';

    public function handle(): int
    {
        // Always guarantee the platform owner exists — demo seeding wipes
        // business data but must never leave the install without a super_owner
        // (otherwise the Super Admin cannot change the business type and the
        // Platform nav group stays hidden). Idempotent and non-destructive.
        app(SuperOwnerSeeder::class)->run();

        $type = $this->argument('type');
        $all = (bool) $this->option('all');

        if ($all) {
            $this->warn('Wiping business data and seeding an independent demo business for EVERY vertical...');
            app(BusinessTypeDemoSeeder::class)->runAll();
            $this->info('All business types seeded.');
            $this->printCounts(null);
            return self::SUCCESS;
        }

        if ($type !== null && ! BusinessType::isValid($type)) {
            $this->error("Unknown business type '{$type}'. Valid types: ".implode(', ', array_keys(BusinessType::all())).'.');
            return self::FAILURE;
        }

        $resolved = BusinessType::resolve($type);

        $this->warn('Wiping business data and seeding "'.$resolved.'"...');
        app(BusinessTypeDemoSeeder::class)->run($type);

        $this->info('Business type "'.$resolved.'" seeded successfully.');
        $this->printCounts($resolved);

        return self::SUCCESS;
    }

    private function printCounts(?string $type): void
    {
        $scope = $type !== null
            ? ['business_type', $type]
            : null;
        $cat = \App\Models\Category::query()->when($scope, fn ($q) => $q->where($scope[0], $scope[1]))->count();
        $prod = \App\Models\Product::query()->when($scope, fn ($q) => $q->where($scope[0], $scope[1]))->count();
        $this->info('Categories: '.$cat);
        $this->info('Products: '.$prod);
    }
}
