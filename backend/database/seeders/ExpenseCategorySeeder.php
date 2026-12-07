<?php

namespace Database\Seeders;

use App\Models\ExpenseCategory;
use Illuminate\Database\Seeder;

class ExpenseCategorySeeder extends Seeder
{
    public function run(): void
    {
        $defaults = [
            'general', 'utilities', 'rent', 'salaries', 'inventory', 'transport',
            'marketing', 'maintenance', 'taxes', 'other',
        ];

        foreach ($defaults as $name) {
            ExpenseCategory::firstOrCreate(['name' => $name], ['is_active' => true]);
        }
    }
}
