<?php

namespace Database\Seeders;

use App\Models\CustomerGroup;
use Illuminate\Database\Seeder;

class CustomerGroupSeeder extends Seeder
{
    /**
     * Default customer segments (idempotent).
     */
    public function run(): void
    {
        $groups = [
            ['name' => 'Retail', 'code' => 'retail', 'discount_percent' => 0],
            ['name' => 'Wholesale', 'code' => 'wholesale', 'discount_percent' => 5, 'credit_limit' => 50000],
            ['name' => 'VIP', 'code' => 'vip', 'discount_percent' => 10, 'credit_limit' => 200000],
        ];

        foreach ($groups as $group) {
            CustomerGroup::updateOrCreate(['code' => $group['code']], [
                'name' => $group['name'],
                'discount_percent' => $group['discount_percent'],
                'credit_limit' => $group['credit_limit'] ?? null,
                'is_active' => true,
            ]);
        }

        $this->command->info('Customer groups ready.');
    }
}
