<?php

namespace Database\Seeders;

use App\Models\Unit;
use App\Support\BusinessType;
use Illuminate\Database\Seeder;

/**
 * Seeds the default units of measurement each business type recommends.
 *
 * Idempotent: units are a global list (unique by name), so a shared unit (e.g.
 * "Kg" recommended by both grocery and bakery) is created exactly once. The
 * canonical per-type map lives in {@see BusinessType::defaultUnits()}. Run with
 * `php artisan db:seed --class=BusinessUnitSeeder`.
 */
class BusinessUnitSeeder extends Seeder
{
    public function run(): void
    {
        $created = 0;

        foreach (BusinessType::defaultUnits() as $units) {
            foreach ($units as [$name, $symbol]) {
                if (! Unit::where('name', $name)->exists()) {
                    Unit::create(['name' => $name, 'symbol' => $symbol]);
                    $created++;
                }
            }
        }

        $this->command?->info("Business unit seeder finished: {$created} units created.");
    }
}
