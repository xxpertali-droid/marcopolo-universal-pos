<?php

namespace Database\Seeders;

use App\Models\SupplierGroup;
use Illuminate\Database\Seeder;

class SupplierGroupSeeder extends Seeder
{
    /**
     * Default supplier segments (idempotent).
     */
    public function run(): void
    {
        $groups = [
            ['name' => 'Local', 'code' => 'local'],
            ['name' => 'Distributor', 'code' => 'distributor'],
            ['name' => 'Manufacturer', 'code' => 'manufacturer'],
        ];

        foreach ($groups as $group) {
            SupplierGroup::updateOrCreate(['code' => $group['code']], [
                'name' => $group['name'],
                'is_active' => true,
            ]);
        }

        $this->command->info('Supplier groups ready.');
    }
}
