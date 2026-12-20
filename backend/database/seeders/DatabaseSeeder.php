<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the MarcoPolo POS database.
     */
    public function run(): void
    {
        $this->call([
            SettingSeeder::class,
            PaymentMethodSeeder::class,
            UserSeeder::class,
            BranchSeeder::class,
            RegisterSeeder::class,
            CategorySeeder::class,
            ProductSeeder::class,
            InventorySeeder::class,
            CustomerGroupSeeder::class,
            SupplierGroupSeeder::class,
            ExpenseCategorySeeder::class,
            PosOrderSeeder::class,
            BusinessUnitSeeder::class,
            DeviceSeeder::class,
        ]);
    }
}
