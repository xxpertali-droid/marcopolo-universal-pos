<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    /**
     * Create the default admin and cashier accounts. Credentials are
     * overridable via .env so they are never hardcoded in production.
     */
    public function run(): void
    {
        $admin = User::updateOrCreate(
            ['email' => env('ADMIN_EMAIL', 'admin@marcopolo.test')],
            [
                'name' => 'Store Admin',
                'phone' => env('ADMIN_PHONE', '+15550000001'),
                'password' => Hash::make(env('ADMIN_PASSWORD', 'MarcoPolo#Admin1')),
                'role' => 'admin',
                'status' => 'active',
            ]
        );

        $cashier = User::updateOrCreate(
            ['email' => env('CASHIER_EMAIL', 'cashier@marcopolo.test')],
            [
                'name' => 'Maya Johnson',
                'phone' => env('CASHIER_PHONE', '+15550000002'),
                'password' => Hash::make(env('CASHIER_PASSWORD', 'MarcoPolo#Cash1')),
                'role' => 'cashier',
                'status' => 'active',
            ]
        );

        $this->command->info('Admin: '.$admin->email.' / '.env('ADMIN_PASSWORD', 'MarcoPolo#Admin1'));
        $this->command->info('Cashier: '.$cashier->email.' / '.env('CASHIER_PASSWORD', 'MarcoPolo#Cash1'));
        $this->command->warn('Change these passwords in production.');
    }
}
