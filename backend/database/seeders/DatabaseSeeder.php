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
            // Promote/create the platform owner AFTER UserSeeder creates the
            // admin, so the install always has exactly one super_owner. Without
            // this the Super Admin could never change the business type and the
            // sidebar's Platform group (Business Setup / System Reset) stayed
            // hidden. Idempotent: it never demotes an existing super_owner and
            // never deletes data.
            SuperOwnerSeeder::class,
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
